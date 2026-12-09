<?php

namespace App\Crm;

use App\Identity\WorkforceAccess;
use App\Jobs\PrepareCrmImport;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

final class LeadImports
{
    public function __construct(private WorkforceAccess $access, private ImportTable $table, private ImportRows $rows,
        private LeadCatalog $catalog, private LeadWriter $writer, private ContactPhones $phones) {}

    public function upload(User $user, array $input, string $contents, string $format): string
    {
        $hash = hash('sha256', $contents);
        $mapping = $input['columns'] ?? [];
        ksort($mapping);
        $mapping = json_encode($mapping, JSON_THROW_ON_ERROR);
        $id = (string) Str::ulid();
        try {
            $batch = DB::transaction(function () use ($user, $input, $contents, $format, $hash, $mapping, $id): stdClass {
                $actor = $this->lockActor($user);
                $branch = $this->access->branches($actor)->where('id', $input['branch_id'])->firstOrFail()->id;
                $existing = DB::table('crm_imports')->where('branch_id', $branch)->where('request_id', $input['request_id'])->first();
                if ($existing !== null) {
                    $this->checkExpiry($existing);
                    abort_unless($existing->file_hash === $hash && $existing->format === $format
                        && json_decode($existing->mapping, true) === json_decode($mapping, true), 409);

                    return $existing;
                }
                abort_unless(Storage::put($this->path($id), $contents, 'private'), 503);
                DB::table('crm_imports')->insert(['id' => $id, 'organization_id' => $actor->organization_id, 'branch_id' => $branch,
                    'request_id' => $input['request_id'], 'file_hash' => $hash, 'format' => $format, 'mapping' => $mapping,
                    'status' => 'queued', 'expires_at' => now('UTC')->addDay()]);

                return (object) ['id' => $id, 'revision' => 1, 'status' => 'queued'];
            }, 3);
        } catch (Throwable $exception) {
            Storage::delete($this->path($id));

            throw $exception;
        }
        if ($batch->status === 'queued') {
            PrepareCrmImport::dispatch($batch->id, $batch->revision);
        }

        return $batch->id;
    }

    public function query(stdClass $actor): Builder
    {
        return DB::table('crm_imports')->where('organization_id', $actor->organization_id)
            ->whereIn('branch_id', $this->access->branches($actor)->select('id'));
    }

    public function get(stdClass $actor, string $id, bool $lock = false): stdClass
    {
        $batch = $this->query($actor)->where('id', $id)->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $this->checkExpiry($batch);

        return $batch;
    }

    public function refresh(User $user, string $id, int $revision): void
    {
        $next = DB::transaction(function () use ($user, $id, $revision): int {
            $batch = $this->get($this->lockActor($user), $id, lock: true);
            abort_if($batch->status === 'committed' || $revision !== (int) $batch->revision, 409);
            DB::table('crm_imports')->where('id', $id)->update([
                'status' => 'queued', 'revision' => $revision + 1, 'catalog_version' => null, 'error' => null,
            ]);

            return $revision + 1;
        }, 3);
        PrepareCrmImport::dispatch($id, $next);
    }

    public function preview(string $id, int $revision): void
    {
        $batch = $this->pending($id, $revision)->first();
        if ($batch === null) {
            return;
        }
        $contents = Storage::get($this->path($id));
        if ($contents === null || hash('sha256', $contents) !== $batch->file_hash) {
            throw new ImportFormatException('The stored import file is unavailable.');
        }
        try {
            $catalog = $this->catalog->effective($batch->organization_id, $batch->branch_id);
            $rows = $this->rows->prepare($batch, $this->table->rows($contents, $batch->format), $catalog);
        } catch (ImportFormatException $exception) {
            $this->fail($id, $revision, $exception->getMessage());

            return;
        }
        DB::transaction(function () use ($id, $revision, $rows, $catalog): void {
            if (! $this->pending($id, $revision)->lockForUpdate()->first()) {
                return;
            }
            DB::table('crm_import_rows')->where('import_id', $id)->delete();
            foreach ($rows as [$preview, $payload]) {
                DB::table('crm_import_rows')->insert(['import_id' => $id, 'number' => $preview['number'],
                    'preview' => Crypt::encryptString(json_encode($preview, JSON_THROW_ON_ERROR)),
                    'payload' => $payload === null ? null : Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))]);
            }
            $this->pending($id, $revision)->update(['status' => 'ready', 'catalog_version' => $catalog['version']]);
        }, 3);
    }

    public function fail(string $id, int $revision, string $error): void
    {
        $this->pending($id, $revision)->update(['status' => 'failed', 'error' => $error]);
    }

    public function commit(User $user, string $id, array $input): array
    {
        return DB::transaction(function () use ($user, $id, $input): array {
            $actor = $this->lockActor($user);
            $batch = $this->get($actor, $id, lock: true);
            if ($batch->status === 'committed') {
                abort_unless((int) $input['revision'] === (int) $batch->revision, 409);

                return json_decode($batch->result, true, flags: JSON_THROW_ON_ERROR);
            }
            abort_unless($batch->status === 'ready' && (int) $input['revision'] === (int) $batch->revision, 409);
            $catalog = $this->catalog->effective($batch->organization_id, $batch->branch_id);
            abort_unless($catalog['version'] === $batch->catalog_version, 409);
            $decisions = array_column($input['decisions'] ?? [], null, 'row');
            $previewRows = DB::table('crm_import_rows')->where('import_id', $id)->orderBy('number')->get();
            if (array_diff(array_keys($decisions), $previewRows->pluck('number')->all()) !== []) {
                throw ValidationException::withMessages(['decisions' => 'Use row numbers from this preview.']);
            }
            $result = ['created' => 0, 'duplicates' => 0, 'invalid' => 0, 'skipped' => 0, 'leads' => []];
            $createdContacts = [];
            foreach ($previewRows as $row) {
                $preview = $this->decode($row->preview);
                if ($preview['status'] === 'invalid' || $preview['status'] === 'duplicate') {
                    $result[$preview['status'] === 'invalid' ? 'invalid' : 'duplicates']++;

                    continue;
                }
                $decision = $decisions[$row->number] ?? [];
                if (($decision['action'] ?? null) === 'skip') {
                    $result['skipped']++;

                    continue;
                }
                $data = $this->decode($row->payload);
                $reference = $this->rows->reference($batch, $data);
                if ($reference?->fingerprint === $data['fingerprint']) {
                    $result['duplicates']++;

                    continue;
                }
                if ($reference !== null || $preview['status'] === 'conflict') {
                    throw ValidationException::withMessages(['row.'.$row->number => 'Skip the row or review its source reference.']);
                }
                if ($preview['status'] === 'review' && $decision === []) {
                    throw ValidationException::withMessages(['row.'.$row->number => 'Confirm a contact decision for this row.']);
                }
                $catalogInput = $data['catalog'] + ['catalog_version' => $batch->catalog_version];
                $attribution = $this->catalog->validateIntake($catalog, $catalogInput);
                $contact = $this->resolveContact($batch, $row->number, $data, $decision, $createdContacts);
                $lead = $this->writer->create($contact, $data['title'], $actor->id, $user->name, (string) Str::uuid(), $attribution);
                if ($data['reference_key'] !== null) {
                    DB::table('crm_import_references')->insert(['branch_id' => $batch->branch_id, 'reference_key' => $data['reference_key'],
                        'fingerprint' => $data['fingerprint'], 'lead_id' => $lead]);
                }
                $createdContacts[$row->number] = ['id' => $contact, 'phone' => $data['phone']];
                $result['created']++;
                $result['leads'][] = ['row' => $row->number, 'id' => $lead, 'contact_id' => $contact];
            }
            DB::table('crm_imports')->where('id', $id)->update(['status' => 'committed', 'result' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        }, 3);
    }

    public function decode(string $value): array
    {
        return json_decode(Crypt::decryptString($value), true, flags: JSON_THROW_ON_ERROR);
    }

    public function purge(): void
    {
        $expired = DB::table('crm_imports')->where('purged', false)->where('expires_at', '<=', now('UTC'))->orderBy('id');
        foreach ($expired->lazyById(100) as $batch) {
            DB::transaction(function () use ($batch): void {
                $query = DB::table('crm_imports')->where('id', $batch->id)->where('purged', false);
                $current = $query->lockForUpdate()->first();
                if ($current === null || ! Storage::delete($this->path($batch->id))) {
                    return;
                }
                DB::table('crm_import_rows')->where('import_id', $batch->id)->delete();
                if ($current->status === 'committed') {
                    $query->update(['purged' => true, 'mapping' => '[]']);
                } else {
                    $query->delete();
                }
            }, 3);
        }
    }

    private function resolveContact(stdClass $batch, int $row, array $data, array $decision, array $earlier): string
    {
        $action = $decision['action'] ?? null;
        $contact = $data['contact_id'];
        if ($action === 'reuse_row') {
            $match = $earlier[$decision['contact_row']] ?? null;
            if ($contact === null && $match !== null && $match['phone'] === $data['phone']) {
                return $match['id'];
            }
        } elseif ($action === 'use_contact' || ($action === null && $contact !== null)) {
            $id = $decision['contact_id'] ?? $contact;
            $local = DB::table('crm_contacts')->where('branch_id', $batch->branch_id)->where('id', $id)->first();
            if ($local !== null && ($contact === $local->id || ($contact === null && $this->phones->matches($local->encrypted_phone, $data['phone'])))) {
                return $local->id;
            }
        } elseif ($contact === null && ($action === 'create' || ($action === null && $this->rows->candidates($batch, $data) === []))) {
            return $this->writer->contact($batch->organization_id, $batch->branch_id, $data['name'], $data['phone']);
        }

        throw ValidationException::withMessages(['row.'.$row => 'Confirm a matching contact in this branch, create a separate contact, or skip this row.']);
    }

    private function pending(string $id, int $revision): Builder
    {
        return DB::table('crm_imports')->where('id', $id)->where('revision', $revision)->where('status', 'queued')
            ->where('expires_at', '>', now('UTC'));
    }

    private function lockActor(User $user): stdClass
    {
        return $this->access->authorize($this->access->lockActor($user), 'crm.intake');
    }

    private function checkExpiry(stdClass $batch): void
    {
        abort_if($batch->status !== 'committed' && strtotime($batch->expires_at.' UTC') <= now()->timestamp, 404);
    }

    private function path(string $id): string
    {
        return 'crm-imports/'.$id;
    }
}
