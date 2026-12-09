<?php

namespace App\Http\Controllers;

use App\Crm\LeadCatalog;
use App\Identity\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

final class CrmCatalogController
{
    public function __construct(private WorkforceAccess $access, private LeadCatalog $catalog) {}

    public function effective(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['branch_id' => ['required', 'string', 'max:48'], 'from_stage_id' => ['nullable', 'ulid']]);
        $branch = $this->access->branches($actor)->where('id', $input['branch_id'])->firstOrFail()->id;
        $catalog = $this->catalog->effective($actor->organization_id, $branch);
        $catalog['stage_targets'] = $this->catalog->stageTargets($actor->organization_id, $catalog['items'], $input['from_stage_id'] ?? null);

        return response()->json(['data' => $catalog]);
    }

    public function settings(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['branch_id' => ['nullable', 'string', 'max:48']]);
        $branch = $this->branch($actor, $input['branch_id'] ?? $actor->branch_id);

        return response()->json(['data' => $this->catalog->items($this->catalog->query($actor->organization_id, $branch))]);
    }

    public function create(Request $request): JsonResponse
    {
        $this->actor($request);
        $input = $request->validate([
            'kind' => ['required', Rule::in(LeadCatalog::KINDS)], 'branch_id' => ['nullable', 'string', 'max:48'],
            'label' => ['required', 'string', 'max:120'], 'options' => ['present', 'array'],
        ]);
        $id = DB::transaction(function () use ($request, $input): string {
            $actor = $this->access->authorize($this->access->lockActor($request->user()), 'crm.intake');
            $branch = $this->branch($actor, $input['branch_id'] ?? null);
            abort_if($branch !== null && ! in_array($input['kind'], LeadCatalog::BRANCH_KINDS, true), 403);
            $id = (string) Str::ulid();
            $options = $this->catalog->validateOptions($actor->organization_id, $input['kind'], $input['options'], $id);
            DB::table('crm_catalog')->insert(['id' => $id, 'organization_id' => $actor->organization_id,
                'branch_id' => $branch, 'kind' => $input['kind'], 'label' => $input['label'],
                'options' => json_encode((object) $options, JSON_THROW_ON_ERROR)]);
            $this->requireInitialStage($actor->organization_id, $input['kind']);

            return $id;
        }, 3);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->actor($request);
        $input = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'label' => ['required', 'string', 'max:120'],
            'archived' => ['required', 'boolean'], 'options' => ['present', 'array']]);
        DB::transaction(function () use ($request, $input, $id): void {
            $actor = $this->access->authorize($this->access->lockActor($request->user()), 'crm.intake');
            $item = $actor->branch_id === null
                ? DB::table('crm_catalog')->where('organization_id', $actor->organization_id)
                : $this->catalog->query($actor->organization_id, $actor->branch_id);
            $current = $item->where('id', $id)->firstOrFail();
            abort_if($actor->branch_id !== null && $current->branch_id === null, 403);
            abort_unless((int) $current->revision === (int) $input['revision'], 409);
            $options = $this->catalog->validateOptions($actor->organization_id, $current->kind, $input['options'], $current->id);
            $item->update(['label' => $input['label'], 'archived' => $input['archived'],
                'revision' => $current->revision + 1, 'options' => json_encode((object) $options, JSON_THROW_ON_ERROR)]);
            $this->requireInitialStage($actor->organization_id, $current->kind);
        }, 3);

        return response()->json(['data' => ['saved' => true]]);
    }

    private function actor(Request $request): stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), 'crm.intake');
    }

    private function branch(stdClass $actor, ?string $branch): ?string
    {
        if ($branch === null) {
            abort_if($actor->branch_id !== null, 403);

            return null;
        }

        return $this->access->branches($actor)->where('id', $branch)->firstOrFail()->id;
    }

    private function requireInitialStage(string $organization, string $kind): void
    {
        if ($kind !== 'stage') {
            return;
        }
        $active = $this->catalog->items($this->catalog->query($organization, null)->where('kind', 'stage')->where('archived', false));
        if ($active !== [] && ! collect($active)->contains(fn ($stage) => $stage['options']->initial)) {
            throw ValidationException::withMessages(['options.initial' => 'Keep at least one active initial stage.']);
        }
    }
}
