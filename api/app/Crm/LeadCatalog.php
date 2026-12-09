<?php

namespace App\Crm;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class LeadCatalog
{
    public const KINDS = ['stage', 'disposition', 'field', 'campaign', 'source'];

    public const BRANCH_KINDS = ['field', 'campaign', 'source'];

    public function query(string $organization, ?string $branch): Builder
    {
        return DB::table('crm_catalog')->where('organization_id', $organization)
            ->where(function (Builder $scope) use ($branch): void {
                $scope->whereNull('branch_id');
                if ($branch !== null) {
                    $scope->orWhere('branch_id', $branch);
                }
            });
    }

    public function items(Builder $query): array
    {
        return $query->orderBy('id')->get()->map(fn ($row) => [
            'id' => $row->id, 'kind' => $row->kind, 'label' => $row->label, 'branch_id' => $row->branch_id,
            'archived' => (bool) $row->archived, 'revision' => (int) $row->revision,
            'options' => json_decode($row->options, false, flags: JSON_THROW_ON_ERROR),
        ])->all();
    }

    public function effective(string $organization, string $branch): array
    {
        $items = $this->items($this->query($organization, $branch)->where('archived', false));

        return ['version' => hash('sha256', json_encode($items, JSON_THROW_ON_ERROR)), 'items' => $items];
    }

    public function intake(string $organization, string $branch, array $input): array
    {
        return $this->validateIntake($this->effective($organization, $branch), $input);
    }

    public function validateIntake(array $catalog, array $input): array
    {
        $this->checkVersion($catalog, $input);
        $items = collect($catalog['items'])->keyBy('id');
        $initial = $items->where('kind', 'stage')->filter(fn ($item) => $item['options']->initial);
        $stage = $input['stage_id'] ?? ($initial->count() === 1 ? $initial->first()['id'] : null);
        if (($stage === null && $items->where('kind', 'stage')->isNotEmpty()) || ($stage !== null && ! $initial->has($stage))) {
            throw ValidationException::withMessages(['stage_id' => 'Choose an active initial stage.']);
        }
        $values = $input['custom_fields'] ?? [];
        $fields = $items->where('kind', 'field');
        $errors = [];
        $snapshots = [];
        foreach ($values as $id => $value) {
            $item = $fields->get($id);
            if ($item === null || ! $this->validValue($item['options'], $value)) {
                $errors["custom_fields.{$id}"] = $item ? 'Enter a valid value for '.$item['label'].'.' : 'Choose an active field in this branch.';

                continue;
            }
            $snapshots[] = $item + ['value' => $value];
        }
        foreach ($fields as $id => $field) {
            if ($field['options']->required && ! array_key_exists($id, $values)) {
                $errors["custom_fields.{$id}"] = $field['label'].' is required.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'stage' => $stage === null ? null : $initial->get($stage),
            'initial_stage' => $stage === null ? null : $initial->get($stage),
            'source' => $this->selection($items->all(), $input['source_id'] ?? null, 'source'),
            'campaign' => $this->selection($items->all(), $input['campaign_id'] ?? null, 'campaign'),
            'disposition' => null, 'custom_fields' => $snapshots,
        ];
    }

    public function stageTargets(string $organization, array $items, ?string $current): array
    {
        $stages = collect($items)->where('kind', 'stage');
        if ($current === null) {
            return $stages->filter(fn ($stage) => $stage['options']->initial)->pluck('id')->all();
        }
        $options = $this->query($organization, null)->where('kind', 'stage')->where('id', $current)->value('options');
        $next = $options === null ? [] : json_decode($options, true, flags: JSON_THROW_ON_ERROR)['next'];

        return $stages->whereInStrict('id', $next)->pluck('id')->all();
    }

    public function change(string $organization, string $branch, array $prior, array $input): array
    {
        $catalog = $this->effective($organization, $branch);
        $this->checkVersion($catalog, $input);
        $items = array_column($catalog['items'], null, 'id');
        $changes = [];
        if (isset($input['stage_id'])) {
            $stage = $this->selection($items, $input['stage_id'], 'stage');
            $current = $prior['stage']->id ?? null;
            if ($stage['id'] !== $current) {
                if (! in_array($stage['id'], $this->stageTargets($organization, $catalog['items'], $current), true)) {
                    throw ValidationException::withMessages(['stage_id' => 'This stage transition is unavailable.']);
                }
                $changes['stage'] = $stage;
            }
        }
        if (isset($input['disposition_id'])) {
            $disposition = $this->selection($items, $input['disposition_id'], 'disposition');
            if ($disposition['options']->note_required && trim($input['note'] ?? '') === '') {
                throw ValidationException::withMessages(['note' => 'This disposition needs a note.']);
            }
            $changes['disposition'] = $disposition;
        }

        return $changes;
    }

    public function validateOptions(string $organization, string $kind, array $options, ?string $id): array
    {
        $rules = match ($kind) {
            'stage' => ['options' => ['array:initial,next'], 'options.initial' => ['required', 'boolean'],
                'options.next' => ['present', 'array', 'list', 'max:100'], 'options.next.*' => ['ulid', 'distinct']],
            'disposition' => ['options' => ['array:note_required'], 'options.note_required' => ['required', 'boolean']],
            'field' => ['options' => ['array:type,required,choices'], 'options.type' => ['required', 'in:text,integer,number,boolean,date,choice'],
                'options.required' => ['required', 'boolean'], 'options.choices' => ['required_if:options.type,choice', 'prohibited_unless:options.type,choice', 'array', 'list', 'max:100'],
                'options.choices.*' => ['required', 'string', 'max:100', 'distinct']],
            default => ['options' => ['array', 'size:0']],
        };
        Validator::make(['options' => $options], $rules)->validate();
        if ($kind === 'stage') {
            $targets = $options['next'];
            $available = $this->query($organization, null)->where('kind', 'stage')->whereIn('id', $targets)->pluck('id')->all();
            if (in_array($id, $targets, true) || array_diff($targets, $available) !== []) {
                throw ValidationException::withMessages(['options.next' => 'Choose other stages in this organization.']);
            }
            $options['initial'] = (bool) $options['initial'];
        }
        foreach (['required', 'note_required'] as $flag) {
            if (array_key_exists($flag, $options)) {
                $options[$flag] = (bool) $options[$flag];
            }
        }

        return $options;
    }

    private function checkVersion(array $catalog, array $input): void
    {
        abort_if(isset($input['catalog_version']) && $input['catalog_version'] !== $catalog['version'], 409);
    }

    private function selection(array $items, ?string $id, string $kind): ?array
    {
        if ($id === null) {
            return null;
        }
        $item = $items[$id] ?? null;
        if (($item['kind'] ?? null) !== $kind) {
            throw ValidationException::withMessages([$kind.'_id' => 'Choose an active '.$kind.' in this branch.']);
        }

        return $item;
    }

    private function validValue(object $field, mixed $value): bool
    {
        return match ($field->type) {
            'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 2000,
            'integer' => is_int($value) && $value >= -9007199254740991 && $value <= 9007199254740991,
            'number' => (is_int($value) || is_float($value)) && is_finite((float) $value),
            'boolean' => is_bool($value),
            'date' => is_string($value) && Validator::make(['value' => $value], ['value' => 'date_format:Y-m-d'])->passes(),
            'choice' => is_string($value) && in_array($value, $field->choices, true),
            default => false,
        };
    }
}
