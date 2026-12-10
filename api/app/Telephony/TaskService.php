<?php

namespace App\Telephony;

use App\Identity\WorkforceAccess;
use App\Identity\PrivilegedAudit;
use App\Workflow\TaskWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

final class TaskService
{
    public function __construct(
        private WorkforceAccess $access,
        private CallService $calls,
        private TaskWorkflow $workflow,
        private PrivilegedAudit $audit,
    ) {}

    public function list(stdClass $actor, array $input): array
    {
        $this->access->authorize($actor, 'telephony.read');

        $now = CarbonImmutable::now('UTC');
        $overdueOnly = filter_var($input['overdue'] ?? false, FILTER_VALIDATE_BOOL);

        $page = $this->scopedTasks($actor)
            ->when(isset($input['status']), fn ($q) => $q->where('tasks.status', $input['status']))
            ->when(isset($input['kind']), fn ($q) => $q->where('tasks.kind', $input['kind']))
            ->when(! ($input['all_kinds'] ?? false), fn ($q) => $q->whereIn('tasks.kind', ['follow_up', 'missed_call_callback']))
            ->when(isset($input['branch_id']), fn ($q) => $q->where('tasks.branch_id', $input['branch_id']))
            ->when(isset($input['owner_id']), fn ($q) => $q->where('tasks.assigned_employee_id', $input['owner_id']))
            ->when(isset($input['team_id']), fn ($q) => $q->where('tasks.team_id', $input['team_id']))
            ->when($overdueOnly, fn ($q) => $q->whereIn('tasks.status', ['open', 'escalated'])
                ->where('tasks.due_at', '<', $now->format('Y-m-d H:i:s.u')))
            ->orderByRaw("case when tasks.status in ('open', 'escalated') then 0 else 1 end")
            ->orderBy('tasks.due_at')
            ->orderBy('tasks.id')
            ->paginate(25, [
                'tasks.*',
                'branches.name as branch_name',
                'teams.name as team_name',
                'users.name as assigned_employee_name',
                'crm_leads.title as lead_title',
                'crm_contacts.name as contact_name',
            ]);

        return [
            'data' => collect($page->items())->map(fn (stdClass $row): array => $this->present($row, $now))->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(stdClass $actor, string $taskId, array $input): array
    {
        $this->access->authorize($actor, 'telephony.read');

        return DB::transaction(function () use ($actor, $taskId, $input): array {
            $task = $this->scopedTasks($actor)->where('tasks.id', $taskId)->lockForUpdate()->first(['tasks.*']);
            abort_unless($task !== null, 404);

            $now = CarbonImmutable::now('UTC');
            $updates = ['updated_at' => $now->format('Y-m-d H:i:s.u')];

            if (array_key_exists('assigned_employee_id', $input)) {
                $this->access->authorize($actor, 'telephony.tasks.manage');
                $assigneeId = $input['assigned_employee_id'];
                if ($assigneeId !== null) {
                    $assignee = DB::table('employees')
                        ->where('id', $assigneeId)
                        ->where('organization_id', $actor->organization_id)
                        ->where('active', true)
                        ->when($task->branch_id !== null, fn ($q) => $q->where('branch_id', $task->branch_id))
                        ->when($actor->team_id !== null, fn ($q) => $q->where('team_id', $actor->team_id))
                        ->first();
                    if ($assignee === null) {
                        throw ValidationException::withMessages([
                            'assigned_employee_id' => 'Choose an active employee in this task\'s branch or team.',
                        ]);
                    }
                    $updates['team_id'] = $assignee->team_id;
                }
                $updates['assigned_employee_id'] = $assigneeId;
            }

            if (isset($input['status'])) {
                if ($input['status'] === 'escalated') {
                    $this->access->authorize($actor, 'telephony.tasks.manage');
                }
                $updates['status'] = $input['status'];
                $updates['completed_at'] = $input['status'] === 'completed'
                    ? $now->format('Y-m-d H:i:s.u')
                    : null;
            }

            if (isset($input['due_at'])) {
                $due = CarbonImmutable::parse((string) $input['due_at'], 'UTC');
                [, $sla] = $this->workflow->deadlines($task->organization_id, $task->branch_id, $task->kind, $now, $due);
                $updates['due_at'] = $due->format('Y-m-d H:i:s.u');
                $updates['sla_due_at'] = $sla?->format('Y-m-d H:i:s.u');
            }

            if (array_key_exists('notes', $input)) {
                $updates['notes'] = $input['notes'];
            }

            DB::table('tasks')->where('id', $task->id)->update($updates);
            if ($actor->id !== $task->assigned_employee_id) {
                $summary = collect($input)->except('notes')->map(fn ($value, $key) => $key.'='.($value ?? 'unassigned'))->implode('; ');
                $this->audit->structure($actor, 'task', $task->id, $task->branch_id, 'overridden', mb_substr($summary, 0, 500));
            }
            if ((isset($input['status']) && in_array($input['status'], ['completed', 'cancelled'], true))
                || array_key_exists('assigned_employee_id', $input) || isset($input['due_at'])) {
                $this->workflow->cancelReminders($task->id);
            }

            $fresh = $this->scopedTasks($actor)->where('tasks.id', $task->id)->firstOrFail([
                'tasks.*',
                'branches.name as branch_name',
                'teams.name as team_name',
                'users.name as assigned_employee_name',
                'crm_leads.title as lead_title',
                'crm_contacts.name as contact_name',
            ]);

            return $this->present($fresh, $now);
        }, 3);
    }

    /**
     * @param  array{request_id: string}  $input
     */
    public function placeCallback(stdClass $actor, string $taskId, array $input): array
    {
        $this->access->authorize($actor, 'telephony.call');

        $task = $this->scopedTasks($actor)->where('tasks.id', $taskId)->firstOrFail(['tasks.*']);
        abort_if(in_array($task->status, ['completed', 'cancelled'], true), 409, 'This callback task is already closed.');

        $payload = [
            'request_id' => $input['request_id'],
            'purpose' => 'callback',
        ];

        if ($task->lead_id !== null) {
            $payload['lead_id'] = $task->lead_id;
        } elseif ($task->contact_id !== null) {
            $contact = DB::table('crm_contacts')->where('id', $task->contact_id)->first(['encrypted_phone', 'erased_at']);
            abort_unless($contact !== null && $contact->erased_at === null, 422, 'Contact number is unavailable.');
            $payload['destination'] = Crypt::decryptString($contact->encrypted_phone);
        } elseif ($task->call_session_id !== null) {
            $session = DB::table('call_sessions')->where('id', $task->call_session_id)->first(['encrypted_destination']);
            abort_unless($session !== null && $session->encrypted_destination !== null, 422, 'Destination number is unavailable for callback.');
            $payload['destination'] = Crypt::decryptString($session->encrypted_destination);
        } else {
            abort(422, 'This task has no callable lead or destination.');
        }

        $result = $this->calls->initiate($actor, $payload);

        if (! $result['replayed']) {
            DB::table('tasks')->where('id', $task->id)->update([
                'attempts' => ((int) $task->attempts) + 1,
                'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }

        return $result;
    }

    private function scopedTasks(stdClass $actor)
    {
        return DB::table('tasks')
            ->leftJoin('branches', 'branches.id', '=', 'tasks.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'tasks.team_id')
            ->leftJoin('employees', 'employees.id', '=', 'tasks.assigned_employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('crm_leads', 'crm_leads.id', '=', 'tasks.lead_id')
            ->leftJoin('crm_contacts', 'crm_contacts.id', '=', 'tasks.contact_id')
            ->where('tasks.organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn ($q) => $q->where('tasks.branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn ($q) => $q->where('tasks.team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn ($q) => $q->where('tasks.assigned_employee_id', $actor->id));
    }

    private function present(stdClass $row, CarbonImmutable $now): array
    {
        $due = CarbonImmutable::parse($row->due_at, 'UTC');
        $open = in_array($row->status, ['open', 'escalated'], true);

        return [
            'id' => $row->id,
            'kind' => $row->kind,
            'title' => $row->title,
            'status' => $row->status,
            'attempts' => (int) $row->attempts,
            'is_overdue' => $open && $due->lt($now),
            'due_at' => Carbon::parse($row->due_at, 'UTC')->toISOString(),
            'sla_due_at' => $row->sla_due_at === null ? null : Carbon::parse($row->sla_due_at, 'UTC')->toISOString(),
            'completed_at' => $row->completed_at === null ? null : Carbon::parse($row->completed_at, 'UTC')->toISOString(),
            'notes' => $row->notes,
            'branch_id' => $row->branch_id,
            'branch_name' => $row->branch_name,
            'team_id' => $row->team_id,
            'team_name' => $row->team_name,
            'assigned_employee_id' => $row->assigned_employee_id,
            'assigned_employee_name' => $row->assigned_employee_name,
            'lead_id' => $row->lead_id,
            'lead_title' => $row->lead_title,
            'contact_id' => $row->contact_id,
            'contact_name' => $row->contact_name,
            'call_session_id' => $row->call_session_id,
        ];
    }
}
