<?php

namespace App\Http\Controllers;

use App\Identity\WorkforceAccess;
use App\Workflow\ScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ScheduleController
{
    public function __construct(private WorkforceAccess $access, private ScheduleService $service) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'schedule.read');
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'status' => ['nullable', Rule::in(['active', 'paused', 'completed', 'cancelled'])],
        ]);
        $result = $this->service->paginate(
            $actor,
            (int) ($input['page'] ?? 1),
            (int) ($input['per_page'] ?? 20),
            $input['status'] ?? null,
        );

        return response()->json(['data' => $result['data'], 'meta' => $result['meta']]);
    }

    public function recipients(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->recipients($this->actor($request, 'schedule.manage'))]);
    }

    public function context(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'schedule.read');

        return response()->json(['data' => [
            'timezone' => DB::table('organizations')->where('id', $actor->organization_id)->value('timezone'),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'schedule.manage');
        $input = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'branch_id' => ['nullable', 'string', 'max:48'],
            'schedule_type' => ['required', Rule::in(['one_time', 'daily', 'weekly', 'monthly'])],
            'recipient_employee_id' => ['required', 'string', 'max:48'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'notification_category' => ['required', 'string', 'max:50'],
            'notification_template' => ['required', 'array'],
            'notification_template.title' => ['required', 'string', 'max:200'],
            'notification_template.body' => ['required', 'string', 'max:1000'],
            'retry_policy' => ['required', 'array'],
            'retry_policy.max_attempts' => ['required', 'integer', 'min:0', 'max:10'],
            'retry_policy.backoff_type' => ['required', Rule::in(['linear', 'exponential', 'fixed'])],
            'retry_policy.initial_delay_seconds' => ['required', 'integer', 'min:30'],
            'retry_policy.max_delay_seconds' => ['nullable', 'integer', 'min:30'],
            'retry_policy.jitter_percent' => ['nullable', 'integer', 'min:0', 'max:50'],
            'retry_policy.retry_on_statuses' => ['nullable', 'array', 'max:10'],
            'retry_policy.retry_on_statuses.*' => ['string', Rule::in(['failed', 'bounced', 'timeout'])],
            'escalation_rules' => ['nullable', 'array'],
            'escalation_rules.after_minutes' => ['required_with:escalation_rules', 'integer', 'min:5', 'max:10080'],
            'escalation_rules.levels' => ['required_with:escalation_rules', 'array', 'min:1', 'max:10'],
            'escalation_rules.levels.*.role' => ['required_with:escalation_rules.levels', 'string', Rule::in(['team_leader', 'branch_admin', 'super_admin'])],
            'escalation_rules.levels.*.delay_minutes' => ['required_with:escalation_rules.levels', 'integer', 'min:5', 'max:10080'],
        ]);

        return response()->json(['data' => $this->service->create($actor, $input)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'schedule.read');
        $schedule = $this->service->findForActor($id, $actor);

        abort_unless($schedule, 404);

        return response()->json(['data' => $schedule]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'schedule.manage');
        $input = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'status' => ['sometimes', Rule::in(['active', 'paused', 'cancelled'])],
            'ends_at' => ['nullable', 'date'],
            'starts_at' => ['sometimes', 'date'],
            'recipient_employee_id' => ['sometimes', 'string', 'max:48'],
            'notification_template' => ['sometimes', 'array'],
            'notification_template.title' => ['required_with:notification_template', 'string', 'max:200'],
            'notification_template.body' => ['required_with:notification_template', 'string', 'max:1000'],
        ]);
        $schedule = $this->service->updateForActor($id, $actor, $input);

        abort_unless($schedule, 404);

        return response()->json(['data' => $schedule]);
    }

    public function calendar(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'schedule.read');
        $input = $request->validate([
            'start' => ['nullable', 'date'],
            'end' => ['nullable', 'date'],
        ]);
        $start = $input['start'] ?? now()->startOfMonth()->toIso8601String();
        $end = $input['end'] ?? now()->endOfMonth()->toIso8601String();

        return response()->json(['data' => $this->service->calendarEvents($actor, $start, $end)]);
    }

    public function upcoming(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'schedule.read');
        $input = $request->validate(['hours' => ['sometimes', 'integer', 'min:1', 'max:168']]);

        return response()->json(['data' => $this->service->upcoming($actor, (int) ($input['hours'] ?? 24))]);
    }

    private function actor(Request $request, string $permission): \stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), $permission);
    }
}
