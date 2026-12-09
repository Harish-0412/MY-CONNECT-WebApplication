<?php

namespace App\Http\Controllers;

use App\Crm\AssignmentEngine;
use App\Identity\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class CrmAssignmentController
{
    public function __construct(private WorkforceAccess $access) {}

    public function queue(Request $request, AssignmentEngine $engine): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['branch_id' => ['nullable', 'string', 'max:48'],
            'page' => ['integer', 'min:1', 'max:1000000']]);
        $page = $engine->queue($actor, $input);

        return response()->json(['data' => $page->items(), 'meta' => [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function owners(Request $request, AssignmentEngine $engine): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate(['branch_id' => ['required', 'string', 'max:48'],
            'team_id' => ['nullable', 'string', 'max:48']]);

        return response()->json(['data' => $engine->owners($actor, $input['branch_id'], $input['team_id'] ?? null)]);
    }

    public function assign(Request $request, AssignmentEngine $engine): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'lead_ids' => ['required', 'array', 'min:1', 'max:200'],
            'lead_ids.*' => ['required', 'ulid', 'distinct'],
            'lead_versions' => ['sometimes', 'array'],
            'lead_versions.*' => ['integer', 'min:1'],
            'employee_id' => ['nullable', 'string', 'max:48'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $engine->assign($actor, $input)]);
    }

    public function roundRobin(Request $request, AssignmentEngine $engine): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'branch_id' => ['required', 'string', 'max:48'],
            'team_id' => ['nullable', 'string', 'max:48'],
            'lead_ids' => ['required', 'array', 'min:1', 'max:200'],
            'lead_ids.*' => ['required', 'ulid', 'distinct'],
            'lead_versions' => ['sometimes', 'array'],
            'lead_versions.*' => ['integer', 'min:1'],
        ]);

        return response()->json(['data' => $engine->roundRobin($actor, $input)]);
    }

    public function history(Request $request, AssignmentEngine $engine, string $id): JsonResponse
    {
        return response()->json(['data' => $engine->history($this->actor($request), $id)]);
    }

    private function actor(Request $request): \stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), 'crm.assign');
    }
}
