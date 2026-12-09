<?php

namespace App\Crm;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use stdClass;

final class ImportRows
{
    private const COLUMNS = ['title', 'contact_id', 'name', 'phone', 'country', 'reference', 'stage_id', 'source_id', 'campaign_id'];

    public function __construct(private LeadCatalog $catalog, private ContactPhones $phones) {}

    public function prepare(stdClass $batch, iterable $records, array $catalog): array
    {
        $mapping = json_decode($batch->mapping, true, flags: JSON_THROW_ON_ERROR);
        $fields = array_column(array_filter($catalog['items'], fn ($item) => $item['kind'] === 'field'), null, 'id');
        $columns = null;
        $rows = [];
        $duplicates = [];
        $references = [];
        $seenPhones = [];
        foreach ($records as $number => [$cells, $formula]) {
            if ($columns === null) {
                $columns = $this->header($cells, $formula, $mapping, $fields);

                continue;
            }
            if (! $formula && ! array_filter($cells, fn ($cell) => trim($cell) !== '')) {
                continue;
            }
            try {
                if ($formula || count($cells) > $columns['width']) {
                    throw ValidationException::withMessages(['row' => $formula ? 'Formula cells are not allowed.' : 'This row has more columns than the header.']);
                }
                $data = $this->normalize($batch, $cells, $columns['map'], $fields);
                $catalogInput = $data['catalog'];
                $catalogInput['catalog_version'] = $catalog['version'];
                $this->catalog->validateIntake($catalog, $catalogInput);
                $row = ['number' => $number, 'title' => $data['title'], 'status' => 'ready', 'errors' => [], 'candidates' => [], 'earlier_rows' => []];
                $this->classify($batch, $data, $row, $duplicates, $references, $seenPhones);
                $rows[] = [$row, $data];
            } catch (ValidationException $exception) {
                $rows[] = [['number' => $number, 'title' => null, 'status' => 'invalid', 'errors' => $exception->errors(),
                    'candidates' => [], 'earlier_rows' => []], null];
            }
        }
        if ($columns === null || $rows === []) {
            throw new ImportFormatException('Include a header and at least one data row.');
        }

        return $rows;
    }

    public function reference(stdClass $batch, array $data): ?stdClass
    {
        if ($data['reference_key'] === null) {
            return null;
        }

        return DB::table('crm_import_references')->where('branch_id', $batch->branch_id)
            ->where('reference_key', $data['reference_key'])->first();
    }

    public function candidates(stdClass $batch, array $data): array
    {
        return $data['phone'] === null ? [] : $this->phones->branchMatches($batch->organization_id, $batch->branch_id, $data['phone']);
    }

    private function classify(stdClass $batch, array $data, array &$row, array &$duplicates, array &$references, array &$seenPhones): void
    {
        $ref = $data['reference_key'];
        $fingerprint = $data['fingerprint'];
        $key = ($ref ?? '').':'.$fingerprint;
        $existing = $this->reference($batch, $data)?->fingerprint ?? ($ref === null ? null : ($references[$ref] ?? null));
        if (isset($duplicates[$key]) || $existing === $fingerprint) {
            $row['status'] = 'duplicate';

            return;
        }
        if ($existing !== null) {
            $row['status'] = 'conflict';
            $row['errors'] = ['reference' => ['This source reference already has different enquiry data. Review the source record or skip this row.']];

            return;
        }
        $duplicates[$key] = true;
        if ($ref !== null) {
            $references[$ref] = $fingerprint;
        }
        if ($data['contact_id'] !== null) {
            return;
        }
        $number = $data['phone'];
        $row['candidates'] = $this->candidates($batch, $data);
        $row['earlier_rows'] = $seenPhones[$number] ?? [];
        $seenPhones[$number][] = $row['number'];
        if ($row['candidates'] !== [] || $row['earlier_rows'] !== []) {
            $row['status'] = 'review';
        }
    }

    private function header(array $cells, bool $formula, array $mapping, array $fields): array
    {
        $headers = array_map(fn ($cell) => mb_strtolower(trim($cell)), $cells);
        if ($formula || in_array('', $headers, true) || count(array_unique($headers)) !== count($headers)) {
            throw new ImportFormatException('Column headers must be nonblank, unique text.');
        }
        if ($mapping === []) {
            $mapping = array_combine($headers, $headers);
        }
        $map = [];
        foreach ($mapping as $target => $header) {
            $index = array_search(mb_strtolower(trim($header)), $headers, true);
            $custom = str_starts_with((string) $target, 'field:') && isset($fields[substr($target, 6)]);
            if ($index === false || in_array($index, $map, true) || (! in_array($target, self::COLUMNS, true) && ! $custom)) {
                throw new ImportFormatException('Map each used column once to a supported field or active custom field.');
            }
            $map[$target] = $index;
        }
        if (! isset($map['title']) || (! isset($map['contact_id']) && ! isset($map['name'], $map['phone'], $map['country']))) {
            throw new ImportFormatException('Map title and contact_id, or title, name, phone and country.');
        }

        return ['map' => $map, 'width' => count($headers)];
    }

    private function normalize(stdClass $batch, array $cells, array $map, array $fields): array
    {
        $data = [];
        $values = [];
        foreach ($map as $key => $index) {
            $value = trim($cells[$index] ?? '');
            if ($value === '') {
                continue;
            }
            if (str_starts_with($key, 'field:')) {
                $id = substr($key, 6);
                $values[$id] = $this->fieldValue($value, $fields[$id]['options']->type);
            } else {
                $data[$key] = $value;
            }
        }
        Validator::make($data, [
            'title' => ['required', 'string', 'max:180'], 'contact_id' => ['sometimes', 'ulid'],
            'name' => ['required_without:contact_id', 'string', 'max:150'],
            'phone' => ['required_without:contact_id', 'string', 'max:40', 'regex:/^[+0-9(). \-]+$/D'],
            'country' => ['required_without:contact_id', 'string', 'size:2'],
            'reference' => ['sometimes', 'string', 'max:150'],
            'stage_id' => ['sometimes', 'ulid'], 'source_id' => ['sometimes', 'ulid'], 'campaign_id' => ['sometimes', 'ulid'],
        ])->validate();
        $contact = $data['contact_id'] ?? null;
        if ($contact !== null && ! DB::table('crm_contacts')->where('branch_id', $batch->branch_id)->where('id', $contact)->exists()) {
            throw ValidationException::withMessages(['contact_id' => 'Select a contact in this branch.']);
        }
        $phone = $contact === null ? $this->phones->normalize($data['phone'], $data['country']) : null;
        ksort($values);
        $catalog = array_intersect_key($data, array_flip(['stage_id', 'source_id', 'campaign_id']));
        ksort($catalog);
        $catalog['custom_fields'] = $values;
        $reference = isset($data['reference']) ? $this->digest([$catalog['source_id'] ?? null, $data['reference']]) : null;
        $fingerprint = $this->digest([$this->canonical($data['title']), $contact, $phone,
            $contact === null ? $this->canonical($data['name']) : null, $catalog]);

        return ['title' => $data['title'], 'name' => $data['name'] ?? null, 'contact_id' => $contact, 'phone' => $phone,
            'catalog' => $catalog, 'reference_key' => $reference, 'fingerprint' => $fingerprint];
    }

    private function fieldValue(string $value, string $type): mixed
    {
        return match ($type) {
            'integer' => preg_match('/^[+-]?\d{1,16}$/D', $value) ? (int) $value : $value,
            'number' => is_numeric($value) && is_finite((float) $value) ? (float) $value : $value,
            'boolean' => match (strtolower($value)) {
                'true', '1' => true,
                'false', '0' => false,
                default => $value,
            },
            default => $value,
        };
    }

    private function digest(array $parts): string
    {
        // Keep stable retry keys across encryption-key rotations. The inputs never leave the API.
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function canonical(string $text): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($text)));
    }
}
