<?php

namespace App\Http\Controllers;

use App\Identity\WorkforceAccess;
use App\Telephony\TaskService;
use App\Workflow\TaskPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class WorkflowController
{
    public function __construct(private WorkforceAccess $access, private TaskPolicy $policies, private TaskService $tasks) {}

    public function policies(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request->attributes->get('workforce.employee'), 'schedule.manage');

        return response()->json(['data' => $this->policies->list($actor)]);
    }

    public function savePolicy(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request->attributes->get('workforce.employee'), 'schedule.manage');
        $input = $request->validate([
            'branch_id' => ['nullable', 'string', 'max:48'],
            'kind' => ['required', Rule::in(['lead_follow_up', 'follow_up', 'missed_call_callback'])],
            'due_after_minutes' => ['required', 'integer', 'min:0', 'max:43200'],
            'sla_after_minutes' => ['required', 'integer', 'min:0', 'max:43200'],
            'reminder_before_minutes' => ['nullable', 'integer', 'min:0', 'max:43200'],
        ]);

        return response()->json(['data' => $this->policies->save($actor, $input)]);
    }

    public function tasks(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'completed', 'cancelled', 'escalated'])],
            'kind' => ['nullable', Rule::in(['lead_follow_up', 'follow_up', 'missed_call_callback'])],
            'overdue' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'string', 'max:48'],
            'owner_id' => ['nullable', 'string', 'max:48'],
            'page' => ['integer', 'min:1', 'max:1000000'],
        ]);
        $input['all_kinds'] = true;

        return response()->json($this->tasks->list($request->attributes->get('workforce.employee'), $input));
    }
}
