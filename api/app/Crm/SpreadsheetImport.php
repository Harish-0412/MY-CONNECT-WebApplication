<?php

namespace App\Crm;

use App\Identity\PrivilegedAudit;
use App\Identity\WorkforceAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class SpreadsheetImport
{
    private const REQUIRED = ['title', 'name', 'phone', 'country'];

    public const STATUSES = ['accepted', 'duplicate', 'review', 'rejected'];

    public function __construct(
        private ContactPhones $phones,
        private LeadCatalog $catalog,
        private WorkforceAccess $access,
    ) {}

    public function preview(stdClass $actor, string $branch, array $input, UploadedFile $file): array
    {
        $bytes = (int) config('crm.import_max_bytes');
        abort_unless($bytes > 0, 503, 'The import size limit is not configured.');
        if ($file->getSize() > $bytes) {
            throw ValidationException::withMessages(['file' => 'The file is larger than '.$this->megabytes($bytes).' MB.']);
        }
        $reader = app(SpreadsheetReader::class);
        $format = $reader->format($file->getClientOriginalName(), $file->getMimeType());
        $sheet = $reader->rows($file->getRealPath(), $format);
        $headers = $this->headers(array_shift($sheet) ?? []);
        foreach (self::REQUIRED as $column) {
            if (! in_array($column, $headers, true)) {
                throw ValidationException::withMessages(['file' => 'The header row needs the columns: '.implode(', ', self::REQUIRED).'.']);
            }
        }
        $rows = array_values(array_filter($sheet, fn ($row) => array_filter($row, fn ($cell) => trim((string) $cell) !== '') !== []));
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The file has no data rows below the header.']);
        }
        $maximum = (int) config('crm.import_max_rows');
        abort_unless($maximum > 0, 503, 'The import row limit is not configured.');
        if (count($rows) > $maximum) {
            throw ValidationException::withMessages(['file' => 'The file has more than '.$maximum.' rows. Split it into smaller files.']);
        }

        return DB::transaction(function () use ($actor, $branch, $input, $file, $format, $headers, $rows): array {
            $this->lock($actor);
            $existing = DB::table('crm_import_batches')->where('created_by', $actor->id)
                ->where('request_id', $input['request_id'])->first();
            if ($existing !== null) {
                abort_unless($existing->branch_id === $branch, 409, 'This request ID belongs to another branch.');

                return $this->summary($existing) + ['replayed' => true];
            }
            $catalog = $this->catalog->effective($actor->organization_id, $branch);
            abort_if(isset($input['catalog_version']) && $input['catalog_version'] !== $catalog['version'], 409,
                'The branch catalog changed. Reload it before uploading.');
            $maps = $this->labelMaps($catalog['items']);
            $batchId = $this->store($actor, $branch, $input, $file, $format, $catalog['version'], $headers, $rows, $maps);
            $this->audit($actor, 'crm.import.previewed', $batchId, $branch);
            $stored = DB::table('crm_import_batches')->join('branches', 'branches.id', '=', 'crm_import_batches.branch_id')
                ->where('crm_import_batches.id', $batchId)->first(['crm_import_batches.*', 'branches.name as branch']);

            return $this->summary($stored) + ['replayed' => false];
        }, 3);
    }

    public function commit(stdClass $actor, string $id): array
    {
        return DB::transaction(function () use ($actor, $id): array {
            $this->lock($actor);
            $batch = DB::table('crm_import_batches')->where('organization_id', $actor->organization_id)
                ->whereIn('branch_id', $this->branches($actor))->where('id', $id)->lockForUpdate()->first();
            abort_unless($batch, 404);
            if ($batch->status === 'committed') {
                return ['replayed' => true] + $this->summary($batch);
            }
            abort_if($batch->status === 'expired' || strtotime($batch->expires_at) < time(), 410,
                'This preview expired. Upload the file again.');
            $catalog = $this->catalog->effective($actor->organization_id, $batch->branch_id);
            abort_if($catalog['version'] !== $batch->catalog_version, 409,
                'The branch catalog changed. Preview the file again.');
            $created = ['contacts' => 0, 'leads' => 0];
            $fresh = [];
            $rows = DB::table('crm_import_rows')->where('batch_id', $id)->orderBy('row_number')->get();
            foreach ($rows as $row) {
                if ($row->status !== 'accepted' || $row->lead_id !== null) {
                    continue;
                }
                $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
                $contact = $row->contact_id;
                if ($contact === null) {
                    $key = $row->phone_index_id.'|'.mb_strtolower($payload['name']);
                    $contact = $fresh[$key] ?? null;
                    if ($contact === null) {
                        $contact = (string) Str::ulid();
                        DB::table('crm_contacts')->insert(['id' => $contact, 'name' => $payload['name'],
                            'branch_id' => $batch->branch_id, 'phone_index_id' => $row->phone_index_id,
                            'encrypted_phone' => $row->encrypted_phone]);
                        $fresh[$key] = $contact;
                        $created['contacts']++;
                    }
                }
                $lead = $this->createLead($batch, $row, $payload, $contact);
                $created['leads']++;
                DB::table('crm_import_rows')->where('id', $row->id)->update(['contact_id' => $contact, 'lead_id' => $lead]);
            }
            $totals = json_decode($batch->totals, true, flags: JSON_THROW_ON_ERROR);
            $result = $created + ['total_rows' => $totals['total'], 'skipped' => $totals['total'] - $created['leads']];
            DB::table('crm_import_batches')->where('id', $id)->update([
                'status' => 'committed', 'committed_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'result' => json_encode($result, JSON_THROW_ON_ERROR),
            ]);
            $this->audit($actor, 'crm.import.committed', $id, $batch->branch_id);

            return ['replayed' => false] + $result + $this->summary(
                DB::table('crm_import_batches')->join('branches', 'branches.id', '=', 'crm_import_batches.branch_id')
                    ->where('crm_import_batches.id', $id)->first(['crm_import_batches.*', 'branches.name as branch'])
            );
        }, 3);
    }

    public function list(stdClass $actor, array $input): LengthAwarePaginator
    {
        $page = DB::table('crm_import_batches')
            ->join('branches', 'branches.id', '=', 'crm_import_batches.branch_id')
            ->join('employees', 'employees.id', '=', 'crm_import_batches.created_by')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->where('crm_import_batches.organization_id', $actor->organization_id)
            ->whereIn('crm_import_batches.branch_id', $this->branches($actor))
            ->when(isset($input['branch_id']), fn (Builder $query) => $query->where('crm_import_batches.branch_id', $input['branch_id']))
            ->orderByDesc('crm_import_batches.created_at')->orderByDesc('crm_import_batches.id')
            ->paginate(25, ['crm_import_batches.*', 'branches.name as branch', 'users.name as created_by_name']);
        $page->getCollection()->transform(fn ($row) => $this->summary($row));

        return $page;
    }

    public function show(stdClass $actor, string $id): array
    {
        $batch = DB::table('crm_import_batches')->join('branches', 'branches.id', '=', 'crm_import_batches.branch_id')
            ->where('crm_import_batches.organization_id', $actor->organization_id)
            ->whereIn('crm_import_batches.branch_id', $this->branches($actor))
            ->where('crm_import_batches.id', $id)->first(['crm_import_batches.*', 'branches.name as branch']);
        abort_unless($batch, 404);

        return $this->summary($batch) + ['expired' => $batch->status === 'preview' && strtotime($batch->expires_at) < time()];
    }

    public function rows(stdClass $actor, string $id, int $page): array
    {
        $this->show($actor, $id);
        $page = DB::table('crm_import_rows')->where('batch_id', $id)->orderBy('row_number')
            ->paginate(50, ['id', 'row_number', 'status', 'errors', 'lead_id', 'contact_id'], 'page', $page);

        return ['data' => array_map(fn ($row) => [
            'id' => $row->id, 'row_number' => (int) $row->row_number, 'status' => $row->status,
            'lead_id' => $row->lead_id, 'contact_id' => $row->contact_id,
            'errors' => $row->errors === null ? [] : array_values((array) json_decode($row->errors, true, flags: JSON_THROW_ON_ERROR)),
        ], $page->items()), 'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    public function errorRows(stdClass $actor, string $id): array
    {
        $this->show($actor, $id);

        return DB::table('crm_import_rows')->where('batch_id', $id)->whereIn('status', ['rejected', 'review'])
            ->orderBy('row_number')->get(['row_number', 'status', 'errors'])
            ->map(fn ($row) => [(string) $row->row_number, $row->status,
                implode(' ', array_values((array) json_decode((string) $row->errors, true, flags: JSON_THROW_ON_ERROR)))])
            ->all();
    }

    private function store(stdClass $actor, string $branch, array $input, UploadedFile $file, string $format,
        string $version, array $headers, array $rows, array $maps): string
    {
        $id = (string) Str::ulid();
        $now = now('UTC');
        $totals = ['total' => 0, 'accepted' => 0, 'duplicate' => 0, 'review' => 0, 'rejected' => 0];
        $seen = [];
        $references = [];
        $records = [];
        foreach ($rows as $index => $cells) {
            $totals['total']++;
            $number = $index + 2;
            $result = $this->row($actor, $branch, $headers, $cells, $maps, $seen, $references, $number);
            $totals[$result['status']]++;
            $records[] = $result + ['row_number' => $number, 'request_id' => (string) Str::uuid()];
        }
        DB::table('crm_import_batches')->insert([
            'id' => $id, 'organization_id' => $actor->organization_id, 'branch_id' => $branch,
            'created_by' => $actor->id, 'request_id' => $input['request_id'],
            'filename' => mb_substr($file->getClientOriginalName(), 0, 200), 'format' => $format,
            'size_bytes' => $file->getSize(), 'catalog_version' => $version, 'status' => 'preview',
            'totals' => json_encode($totals, JSON_THROW_ON_ERROR),
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'expires_at' => $now->copy()->addHours((int) config('crm.import_expiry_hours'))->format('Y-m-d H:i:s'),
        ]);
        foreach (array_chunk($records, 100) as $chunk) {
            DB::table('crm_import_rows')->insert(array_map(fn ($record) => [
                'id' => (string) Str::ulid(), 'batch_id' => $id, 'row_number' => $record['row_number'],
                'status' => $record['status'], 'errors' => json_encode($record['errors'], JSON_THROW_ON_ERROR),
                'payload' => $record['payload'] === null ? null : json_encode($record['payload'], JSON_THROW_ON_ERROR),
                'encrypted_phone' => $record['encrypted_phone'], 'phone_index_id' => $record['phone_index_id'],
                'contact_id' => $record['contact_id'], 'lead_id' => null, 'request_id' => $record['request_id'],
            ], $chunk));
        }

        return $id;
    }

    private function row(stdClass $actor, string $branch, array $headers, array $cells, array $maps,
        array &$seen, array &$references, int $line): array
    {
        $empty = ['status' => 'rejected', 'errors' => [], 'payload' => null, 'encrypted_phone' => null,
            'phone_index_id' => null, 'contact_id' => null];
        $values = [];
        foreach ($headers as $index => $header) {
            $values[$header] = trim((string) ($cells[$index] ?? ''));
        }
        $errors = [];
        foreach (self::REQUIRED as $column) {
            if (($values[$column] ?? '') === '') {
                $errors[] = ucfirst($column).' is required.';
            }
        }
        foreach ($values as $value) {
            if ($value !== '' && preg_match('/^[=@+\-]/', $value)) {
                $errors[] = 'A cell starts with a formula character. Replace it with a value.';

                break;
            }
        }
        if ($errors !== []) {
            return ['status' => 'rejected', 'errors' => $errors] + $empty;
        }
        $name = mb_substr($values['name'], 0, 150);
        $title = mb_substr($values['title'], 0, 180);
        $reference = ($values['reference'] ?? '') === '' ? null : mb_substr($values['reference'], 0, 120);
        try {
            $number = $this->phones->normalize($values['phone'], strtoupper($values['country']));
        } catch (ValidationException $exception) {
            return ['status' => 'rejected', 'errors' => array_values($exception->errors()['phone'] ?? ['Enter a valid phone number.'])] + $empty;
        }
        $owner = null;
        if (($values['owner_email'] ?? '') !== '') {
            $owner = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
                ->where('employees.branch_id', $branch)->where('employees.active', true)
                ->whereIn('employees.role', ['employee', 'team_leader'])
                ->where('users.email', mb_strtolower($values['owner_email']))
                ->first(['employees.id', 'employees.team_id', 'users.name']);
            if ($owner === null) {
                $errors[] = 'The owner is not an active employee in this branch.';
            }
        }
        $selection = ['stage_id' => null, 'source_id' => null, 'campaign_id' => null];
        foreach (['stage' => 'stage_id', 'source' => 'source_id', 'campaign' => 'campaign_id'] as $column => $key) {
            $value = $values[$column] ?? '';
            if ($value === '') {
                continue;
            }
            $item = $maps[$column][mb_strtolower($value)] ?? null;
            if ($item === null || $item['archived']) {
                $errors[] = 'The '.$column.' "'.mb_substr($value, 0, 60).'" is not active in this branch.';
            } else {
                $selection[$key] = $item['id'];
            }
        }
        $custom = [];
        foreach ($maps['field'] as $label => $field) {
            if (! array_key_exists($label, $values) || $values[$label] === '') {
                continue;
            }
            $converted = $this->value($field['options'], $values[$label]);
            if ($converted === null) {
                $errors[] = 'The value for '.$field['label'].' is not valid.';
            } else {
                $custom[$field['id']] = $converted;
            }
        }
        if ($errors !== []) {
            return ['status' => 'rejected', 'errors' => $errors] + $empty;
        }
        $index = $this->phones->lookup($actor->organization_id, $number);
        if ($index !== null && DB::table('crm_suppressions')->where('organization_id', $actor->organization_id)
            ->where('phone_index_id', $index)->exists()) {
            return ['status' => 'rejected', 'errors' => [
                'This contact has an active privacy restriction. Review the privacy requests before importing.',
            ]] + $empty;
        }
        $matches = $index === null ? collect() : DB::table('crm_contacts')->where('branch_id', $branch)
            ->where('phone_index_id', $index)->whereNull('erased_at')->get(['id', 'name']);
        $contact = null;
        if ($matches->count() === 1 && mb_strtolower($matches->first()->name) === mb_strtolower($name)) {
            $contact = $matches->first()->id;
        } elseif ($matches->count() > 0) {
            $errors[] = 'This phone matches a different contact in this branch. Open the enquiry manually to choose the person.';
        }
        $content = implode('|', [mb_strtolower($name), mb_strtolower($title), $number]);
        if ($contact === null && isset($seen[$content])) {
            return ['status' => 'duplicate', 'errors' => [
                'This row repeats row '.$seen[$content].'. Only the first copy is imported.',
            ]] + $empty;
        }
        if ($reference !== null) {
            if (isset($references[$reference])) {
                return ['status' => 'duplicate', 'errors' => [
                    'This row repeats enquiry reference '.$reference.'. Only the first copy is imported.',
                ]] + $empty;
            }
            $prior = DB::table('crm_lead_references')->join('crm_leads', 'crm_leads.id', '=', 'crm_lead_references.lead_id')
                ->join('crm_contacts', 'crm_contacts.id', '=', 'crm_leads.contact_id')
                ->where('crm_lead_references.branch_id', $branch)->where('crm_lead_references.reference', $reference)
                ->first(['crm_leads.title', 'crm_contacts.name']);
            if ($prior !== null) {
                $same = mb_strtolower($prior->name) === mb_strtolower($name)
                    && mb_strtolower($prior->title) === mb_strtolower($title);

                return ['status' => $same ? 'duplicate' : 'review', 'errors' => [$same
                    ? 'This enquiry reference is already imported in this branch.'
                    : 'This enquiry reference is already used by different content. Review it before importing.']] + $empty;
            }
        }
        $attribution = null;
        try {
            $attribution = $this->catalog->intake($actor->organization_id, $branch, $selection + [
                'custom_fields' => $custom, 'catalog_version' => null,
            ]);
        } catch (ValidationException $exception) {
            return ['status' => 'review', 'errors' => array_values($exception->errors())] + $empty;
        }
        $seen[$content] = $line;
        if ($reference !== null) {
            $references[$reference] = true;
        }
        $storage = $this->phones->storage($actor->organization_id, $number);

        return ['status' => 'accepted', 'errors' => [], 'payload' => [
            'name' => $name, 'title' => $title, 'reference' => $reference,
            'owner_id' => $owner?->id, 'owner_name' => $owner?->name, 'team_id' => $owner?->team_id,
            'attribution' => $attribution,
        ], 'encrypted_phone' => $storage['encrypted_phone'], 'phone_index_id' => $storage['phone_index_id'],
            'contact_id' => $contact];
    }

    private function value(object $options, string $value): mixed
    {
        return match ($options->type) {
            'text' => mb_substr($value, 0, 2000),
            'integer' => preg_match('/^-?\d+$/', $value) ? (int) $value : null,
            'number' => is_numeric($value) ? (float) $value : null,
            'boolean' => in_array(mb_strtolower($value), ['true', 'yes', '1'], true) ? true
                : (in_array(mb_strtolower($value), ['false', 'no', '0'], true) ? false : null),
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null,
            'choice' => in_array($value, $options->choices ?? [], true) ? $value : null,
            default => null,
        };
    }

    private function createLead(object $batch, object $row, array $payload, string $contact): string
    {
        $id = (string) Str::ulid();
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        if ($payload['reference'] !== null) {
            DB::table('crm_lead_references')->insert(['branch_id' => $batch->branch_id,
                'reference' => $payload['reference'], 'lead_id' => $id]);
        }
        DB::table('crm_leads')->insert([
            'id' => $id, 'contact_id' => $contact, 'team_id' => $payload['team_id'],
            'owner_id' => $payload['owner_id'], 'owner_name' => $payload['owner_name'],
            'created_by' => $batch->created_by, 'request_id' => $row->request_id, 'title' => $payload['title'],
            'created_at' => $now, 'version' => 1,
            'attribution' => $payload['attribution'] === null ? null : json_encode($payload['attribution'], JSON_THROW_ON_ERROR),
        ]);
        DB::table('crm_lead_events')->insert(['id' => (string) Str::ulid(), 'lead_id' => $id, 'kind' => 'lead.imported',
            'actor_id' => $batch->created_by, 'actor_name' => $this->actorName($batch->created_by),
            'occurred_at' => $now, 'note' => 'Imported from '.$batch->filename]);

        return $id;
    }

    private function headers(array $row): array
    {
        $headers = [];
        foreach ($row as $cell) {
            $header = preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim((string) $cell))) ?? '';
            $headers[] = trim($header, '_');
        }
        foreach ($headers as $header) {
            if ($header === '' || ! preg_match('/^[a-z0-9_]+$/', $header)) {
                throw ValidationException::withMessages(['file' => 'Every header cell needs a name.']);
            }
        }
        if (count(array_unique($headers)) !== count($headers)) {
            throw ValidationException::withMessages(['file' => 'The header row repeats a column name.']);
        }

        return $headers;
    }

    private function labelMaps(array $items): array
    {
        $maps = ['stage' => [], 'source' => [], 'campaign' => [], 'field' => []];
        foreach ($items as $item) {
            if (! isset($maps[$item['kind']])) {
                continue;
            }
            $label = mb_strtolower($item['label']);
            $maps[$item['kind']][$label] = $item;
            $maps[$item['kind']][$item['id']] = $item;
            if ($item['kind'] === 'field') {
                $maps['field'][preg_replace('/[^a-z0-9]+/', '_', $label) ?? $label] = $item;
            }
        }

        return $maps;
    }

    private function summary(object $batch): array
    {
        $decode = fn ($value) => is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value;

        return ['id' => $batch->id, 'branch' => $batch->branch ?? null, 'filename' => $batch->filename,
            'format' => $batch->format, 'status' => $batch->status, 'totals' => $decode($batch->totals) ?? [
                'total' => 0, 'accepted' => 0, 'duplicate' => 0, 'review' => 0, 'rejected' => 0,
            ],
            'result' => $decode($batch->result ?? null), 'expires_at' => $batch->expires_at,
            'committed_at' => $batch->committed_at ?? null, 'created_at' => $batch->created_at ?? null,
            'created_by_name' => $batch->created_by_name ?? null];
    }

    private function lock(stdClass $actor): void
    {
        DB::table('organizations')->where('id', $actor->organization_id)->lockForUpdate()->first();
    }

    private function branches(stdClass $actor): array
    {
        return $this->access->branches($actor)->pluck('id')->all();
    }

    private function actorName(string $employee): string
    {
        return (string) DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.id', $employee)->value('users.name');
    }

    private function audit(stdClass $actor, string $action, string $id, string $branch): void
    {
        app(PrivilegedAudit::class)->record($actor,
            (object) ['id' => $actor->id, 'organization_id' => $actor->organization_id,
                'branch_id' => $branch, 'team_id' => null],
            $action, 'Spreadsheet import '.$id);
    }

    private function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.');
    }
}
