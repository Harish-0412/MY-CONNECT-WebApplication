<?php

namespace App\Telephony;

use App\Crm\LeadCatalog;
use App\Identity\PrivilegedAudit;
use App\Identity\WorkforceAccess;
use App\Workflow\TaskWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class DispositionService
{
    public const ONE_TAP_OUTCOMES = [
        'no_answer' => 'No answer',
        'busy' => 'Line busy',
        'failed' => 'Call failed',
        'cancelled' => 'Call cancelled',
        'missed' => 'Missed call',
    ];

    public function __construct(
        private WorkforceAccess $access,
        private LeadCatalog $catalog,
        private PrivilegedAudit $audit,
        private TaskWorkflow $workflow,
    ) {}

    public function list(stdClass $actor, array $input): array
    {
        $this->access->authorize($actor, 'telephony.read');

        $includeCompleted = filter_var($input['include_completed'] ?? false, FILTER_VALIDATE_BOOL);
        $page = $this->scopedQuery($actor)
            ->when(! $includeCompleted, fn ($q) => $q->whereIn('call_dispositions.status', ['pending', 'supervisor_queue']))
            ->when(isset($input['status']), fn ($q) => $q->where('call_dispositions.status', $input['status']))
            ->orderByRaw("case when call_dispositions.status = 'supervisor_queue' then 0 when call_dispositions.status = 'pending' then 1 else 2 end")
            ->orderByDesc('call_dispositions.created_at')
            ->paginate(25, [
                'call_dispositions.*',
                'call_sessions.direction',
                'call_sessions.destination_masked',
                'call_sessions.duration_seconds',
                'call_sessions.ended_at',
                'call_sessions.lead_id',
                'crm_leads.title as lead_title',
                'crm_contacts.name as contact_name',
                'branches.name as branch_name',
                'teams.name as team_name',
                'accountable_user.name as accountable_employee_name',
                'resolver_user.name as resolved_by_name',
            ]);

        $ids = collect($page->items())->pluck('id')->all();
        $eventsByDisposition = $ids === []
            ? collect()
            : DB::table('call_disposition_events')
                ->leftJoin('employees', 'employees.id', '=', 'call_disposition_events.actor_employee_id')
                ->leftJoin('users', 'users.id', '=', 'employees.user_id')
                ->whereIn('call_disposition_id', $ids)
                ->orderBy('occurred_at')
                ->get(['call_disposition_events.*', 'users.name as actor_name'])
                ->groupBy('call_disposition_id');

        return [
            'data' => collect($page->items())->map(
                fn (stdClass $row): array => $this->present($row, $eventsByDisposition->get($row->id, collect())->all())
            )->all(),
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
    public function submit(stdClass $actor, string $callId, array $input): array
    {
        $this->access->authorize($actor, 'telephony.read');

        $session = $this->scopedSession($actor, $callId);
        abort_unless($session->state === 'terminal', 409, 'A call must reach a terminal state before saving its disposition.');

        return DB::transaction(function () use ($actor, $session, $input): array {
            $disposition = DB::table('call_dispositions')
                ->where('call_session_id', $session->id)
                ->lockForUpdate()
                ->first();
            abort_unless($disposition !== null, 404, 'No pending disposition exists for this call.');

            $requestId = $input['request_id'] ?? null;
            if ($requestId !== null && DB::table('call_disposition_events')
                ->where('call_disposition_id', $disposition->id)
                ->where('request_id', $requestId)
                ->exists()) {
                return ['replayed' => true, 'call_id' => $session->id];
            }

            if ($disposition->status === 'completed') {
                return ['replayed' => true, 'call_id' => $session->id];
            }

            $isOwner = $disposition->accountable_employee_id === $actor->id;
            if (! $isOwner) {
                $this->access->authorize($actor, 'telephony.dispositions.resolve');
                if (trim((string) ($input['reason'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        'reason' => 'Provide a reason when resolving another employee\'s disposition.',
                    ]);
                }
            }

            $oneTap = (bool) ($input['one_tap'] ?? false);
            if ($oneTap && ! array_key_exists($disposition->technical_outcome, self::ONE_TAP_OUTCOMES)) {
                throw ValidationException::withMessages([
                    'one_tap' => 'One-tap confirmation is only available for unanswered or failed calls.',
                ]);
            }

            $now = CarbonImmutable::now('UTC');
            [$label, $catalogItemId, $catalogRevision] = $this->resolveOutcome($session, $disposition, $input, $oneTap);

            $stageId = null;
            if (! empty($input['stage_id'])) {
                $stageId = $this->transitionLeadStage($actor, $session, (string) $input['stage_id'], $label, $input['notes'] ?? null, $now);
            }

            $taskId = $disposition->follow_up_task_id;
            $createRetry = (bool) ($input['create_retry_task'] ?? false);
            $followUpAt = $input['follow_up_at'] ?? null;
            if ($taskId === null && ($followUpAt !== null || $createRetry)) {
                [$dueAt, $slaAt] = $this->workflow->deadlines(
                    $session->organization_id, $session->branch_id, 'follow_up', $now,
                    $followUpAt !== null ? CarbonImmutable::parse((string) $followUpAt, 'UTC') : null,
                );

                $taskId = (string) Str::ulid();
                DB::table('tasks')->insert([
                    'id' => $taskId,
                    'organization_id' => $session->organization_id,
                    'branch_id' => $session->branch_id,
                    'team_id' => $session->team_id,
                    'assigned_employee_id' => $disposition->accountable_employee_id ?? $actor->id,
                    'lead_id' => $session->lead_id,
                    'contact_id' => $session->contact_id,
                    'call_session_id' => $session->id,
                    'kind' => 'follow_up',
                    'dedupe_key' => 'followup:'.$disposition->id,
                    'title' => trim((string) ($input['follow_up_title'] ?? '')) ?: ($createRetry ? 'Retry call: '.$label : 'Follow up: '.$label),
                    'status' => 'open',
                    'attempts' => 0,
                    'due_at' => $dueAt->format('Y-m-d H:i:s.u'),
                    'sla_due_at' => $slaAt?->format('Y-m-d H:i:s.u'),
                    'notes' => $input['notes'] ?? null,
                    'created_at' => $now->format('Y-m-d H:i:s.u'),
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
            }

            DB::table('call_dispositions')->where('id', $disposition->id)->update([
                'status' => 'completed',
                'catalog_item_id' => $catalogItemId,
                'catalog_revision' => $catalogRevision,
                'outcome_label' => $label,
                'notes' => $input['notes'] ?? null,
                'resolution_reason' => $isOwner ? null : ($input['reason'] ?? null),
                'resolved_by_employee_id' => $actor->id,
                'resolved_at' => $now->format('Y-m-d H:i:s.u'),
                'request_id' => $requestId,
                'lead_stage_id' => $stageId,
                'follow_up_task_id' => $taskId,
                'is_one_tap' => $oneTap,
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);

            $kind = $isOwner ? ($oneTap ? 'one_tap' : 'submitted') : 'supervisor_resolved';
            $this->recordEvent($disposition, $actor, $kind, [
                'request_id' => $requestId,
                'outcome_label' => $label,
                'catalog_item_id' => $catalogItemId,
                'catalog_revision' => $catalogRevision,
                'notes' => $input['notes'] ?? null,
                'reason' => $isOwner ? null : ($input['reason'] ?? null),
            ], $now);

            if (! $isOwner) {
                $target = (object) [
                    'id' => $disposition->accountable_employee_id ?? $disposition->id,
                    'organization_id' => $disposition->organization_id,
                    'branch_id' => $disposition->branch_id,
                    'team_id' => $disposition->team_id,
                ];
                $this->audit->record($actor, $target, 'disposition.supervisor_resolved', (string) $input['reason']);
            }

            DB::afterCommit(function () use ($session): void {
                app(AvailabilityService::class)->invalidateRoutingSnapshot($session->organization_id);
            });

            return ['replayed' => false, 'call_id' => $session->id];
        }, 3);
    }

    /**
     * Append a correction to a completed disposition while keeping original employee attribution intact.
     *
     * @param  array<string, mixed>  $input
     */
    public function correct(stdClass $actor, string $dispositionId, array $input): array
    {
        $this->access->authorize($actor, 'telephony.dispositions.resolve');

        return DB::transaction(function () use ($actor, $dispositionId, $input): array {
            $disposition = $this->scopedQuery($actor)
                ->where('call_dispositions.id', $dispositionId)
                ->lockForUpdate()
                ->first(['call_dispositions.*']);
            abort_unless($disposition !== null, 404);
            abort_unless($disposition->status === 'completed', 409, 'Only completed dispositions can be corrected.');

            $session = DB::table('call_sessions')->where('id', $disposition->call_session_id)->firstOrFail();
            $now = CarbonImmutable::now('UTC');
            [$label, $catalogItemId, $catalogRevision] = $this->resolveOutcome($session, $disposition, $input, false);

            DB::table('call_dispositions')->where('id', $disposition->id)->update([
                'catalog_item_id' => $catalogItemId,
                'catalog_revision' => $catalogRevision,
                'outcome_label' => $label,
                'notes' => $input['notes'] ?? $disposition->notes,
                'resolution_reason' => $input['reason'],
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);

            $this->recordEvent($disposition, $actor, 'corrected', [
                'request_id' => $input['request_id'] ?? null,
                'outcome_label' => $label,
                'catalog_item_id' => $catalogItemId,
                'catalog_revision' => $catalogRevision,
                'notes' => $input['notes'] ?? null,
                'reason' => $input['reason'],
            ], $now);

            $target = (object) [
                'id' => $disposition->accountable_employee_id ?? $disposition->id,
                'organization_id' => $disposition->organization_id,
                'branch_id' => $disposition->branch_id,
                'team_id' => $disposition->team_id,
            ];
            $this->audit->record($actor, $target, 'disposition.corrected', (string) $input['reason']);

            return ['disposition_id' => $disposition->id, 'call_id' => $disposition->call_session_id];
        }, 3);
    }

    public function releaseOnOffboarding(stdClass $manager, stdClass $employee, string $reason): void
    {
        $now = CarbonImmutable::now('UTC');
        $pending = DB::table('call_dispositions')
            ->where('organization_id', $employee->organization_id)
            ->where('accountable_employee_id', $employee->id)
            ->where('status', 'pending')
            ->lockForUpdate()
            ->get();

        foreach ($pending as $disposition) {
            DB::table('call_dispositions')->where('id', $disposition->id)->update([
                'status' => 'supervisor_queue',
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $this->recordEvent($disposition, $manager, 'offboarding_reassigned', [
                'reason' => $reason,
                'outcome_label' => $disposition->outcome_label,
            ], $now);
        }

        $taskIds = DB::table('tasks')
            ->where('organization_id', $employee->organization_id)
            ->where('assigned_employee_id', $employee->id)
            ->whereIn('status', ['open', 'escalated'])->pluck('id');
        foreach ($taskIds as $taskId) {
            $this->workflow->cancelReminders($taskId);
        }

        DB::table('tasks')
            ->where('organization_id', $employee->organization_id)
            ->where('assigned_employee_id', $employee->id)
            ->whereIn('status', ['open', 'escalated'])
            ->update([
                'assigned_employee_id' => null,
                'status' => 'escalated',
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
    }

    private function scopedSession(stdClass $actor, string $callId): stdClass
    {
        return DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn ($q) => $q->where('branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn ($q) => $q->where('team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn ($q) => $q->where('employee_id', $actor->id))
            ->where('id', $callId)
            ->firstOrFail();
    }

    private function scopedQuery(stdClass $actor)
    {
        return DB::table('call_dispositions')
            ->join('call_sessions', 'call_sessions.id', '=', 'call_dispositions.call_session_id')
            ->leftJoin('branches', 'branches.id', '=', 'call_dispositions.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'call_dispositions.team_id')
            ->leftJoin('crm_leads', 'crm_leads.id', '=', 'call_sessions.lead_id')
            ->leftJoin('crm_contacts', 'crm_contacts.id', '=', 'call_sessions.contact_id')
            ->leftJoin('employees as accountable_emp', 'accountable_emp.id', '=', 'call_dispositions.accountable_employee_id')
            ->leftJoin('users as accountable_user', 'accountable_user.id', '=', 'accountable_emp.user_id')
            ->leftJoin('employees as resolver_emp', 'resolver_emp.id', '=', 'call_dispositions.resolved_by_employee_id')
            ->leftJoin('users as resolver_user', 'resolver_user.id', '=', 'resolver_emp.user_id')
            ->where('call_dispositions.organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn ($q) => $q->where('call_dispositions.branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn ($q) => $q->where('call_dispositions.team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn ($q) => $q->where('call_dispositions.accountable_employee_id', $actor->id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: ?string, 2: ?int}
     */
    private function resolveOutcome(stdClass $session, stdClass $disposition, array $input, bool $oneTap): array
    {
        if ($oneTap) {
            return [
                self::ONE_TAP_OUTCOMES[$disposition->technical_outcome] ?? ucfirst($disposition->technical_outcome),
                null,
                null,
            ];
        }

        if (! empty($input['catalog_item_id'])) {
            $branchId = $session->branch_id;
            $catalog = $branchId !== null
                ? $this->catalog->effective($session->organization_id, $branchId)
                : ['items' => $this->catalog->items($this->catalog->query($session->organization_id, null)->where('archived', false))];

            $item = collect($catalog['items'])->where('kind', 'disposition')->firstWhere('id', (string) $input['catalog_item_id']);
            if ($item === null) {
                throw ValidationException::withMessages([
                    'catalog_item_id' => 'Choose an active disposition outcome from the catalog.',
                ]);
            }

            if (($item['options']->note_required ?? false) && trim((string) ($input['notes'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'notes' => 'This disposition outcome requires call notes.',
                ]);
            }

            return [$item['label'], $item['id'], $item['revision']];
        }

        $label = trim((string) ($input['outcome_label'] ?? ''));
        if ($label === '') {
            throw ValidationException::withMessages([
                'outcome_label' => 'Choose a disposition outcome or enter an outcome label.',
            ]);
        }

        return [$label, null, null];
    }

    private function transitionLeadStage(
        stdClass $actor,
        stdClass $session,
        string $stageId,
        string $outcomeLabel,
        ?string $notes,
        CarbonImmutable $now,
    ): ?string {
        if ($session->lead_id === null || $session->branch_id === null) {
            return null;
        }

        $lead = DB::table('crm_leads')->where('id', $session->lead_id)->lockForUpdate()->first();
        if ($lead === null) {
            return null;
        }

        $prior = $lead->attribution === null ? [] : (array) json_decode($lead->attribution, false, flags: JSON_THROW_ON_ERROR);
        $changes = $this->catalog->change($session->organization_id, $session->branch_id, $prior, ['stage_id' => $stageId]);

        if ($changes !== []) {
            $next = $changes + $prior;
            DB::table('crm_leads')->where('id', $lead->id)->update([
                'attribution' => json_encode($next, JSON_THROW_ON_ERROR),
                'version' => ((int) $lead->version) + 1,
            ]);
            $actorName = DB::table('users')->where('id', $actor->user_id)->value('name') ?? 'System';
            DB::table('crm_lead_events')->insert([
                'id' => (string) Str::ulid(),
                'lead_id' => $lead->id,
                'actor_id' => $actor->id,
                'actor_name' => $actorName,
                'kind' => 'lead.updated',
                'note' => trim('Call disposition: '.$outcomeLabel.($notes ? ' · '.$notes : '')),
                'attribution' => json_encode($changes, JSON_THROW_ON_ERROR),
                'occurred_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        }

        return $stageId;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function recordEvent(stdClass $disposition, stdClass $actor, string $kind, array $data, CarbonImmutable $now): void
    {
        DB::table('call_disposition_events')->insert([
            'id' => (string) Str::ulid(),
            'call_disposition_id' => $disposition->id,
            'call_session_id' => $disposition->call_session_id,
            'organization_id' => $disposition->organization_id,
            'actor_employee_id' => $actor->id,
            'actor_role' => $actor->role,
            'kind' => $kind,
            'request_id' => $data['request_id'] ?? null,
            'outcome_label' => $data['outcome_label'] ?? null,
            'catalog_item_id' => $data['catalog_item_id'] ?? null,
            'catalog_revision' => $data['catalog_revision'] ?? null,
            'notes' => $data['notes'] ?? null,
            'reason' => $data['reason'] ?? null,
            'snapshot' => json_encode([
                'accountable_employee_id' => $disposition->accountable_employee_id,
                'branch_id' => $disposition->branch_id,
                'team_id' => $disposition->team_id,
            ], JSON_THROW_ON_ERROR),
            'occurred_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
    }

    /**
     * @param  list<stdClass>  $events
     */
    private function present(stdClass $row, array $events): array
    {
        return [
            'id' => $row->id,
            'call_session_id' => $row->call_session_id,
            'status' => $row->status,
            'technical_outcome' => $row->technical_outcome,
            'one_tap_eligible' => array_key_exists($row->technical_outcome, self::ONE_TAP_OUTCOMES),
            'is_one_tap' => (bool) ($row->is_one_tap ?? false),
            'outcome_label' => $row->outcome_label,
            'catalog_item_id' => $row->catalog_item_id,
            'catalog_revision' => $row->catalog_revision === null ? null : (int) $row->catalog_revision,
            'notes' => $row->notes,
            'resolution_reason' => $row->resolution_reason,
            'direction' => $row->direction,
            'destination_masked' => $row->destination_masked,
            'duration_seconds' => $row->duration_seconds === null ? null : (int) $row->duration_seconds,
            'lead_id' => $row->lead_id,
            'lead_title' => $row->lead_title,
            'contact_name' => $row->contact_name,
            'branch_id' => $row->branch_id,
            'branch_name' => $row->branch_name,
            'team_id' => $row->team_id,
            'team_name' => $row->team_name,
            'accountable_employee_id' => $row->accountable_employee_id,
            'accountable_employee_name' => $row->accountable_employee_name,
            'resolved_by_employee_id' => $row->resolved_by_employee_id,
            'resolved_by_name' => $row->resolved_by_name,
            'follow_up_task_id' => $row->follow_up_task_id ?? null,
            'created_at' => Carbon::parse($row->created_at, 'UTC')->toISOString(),
            'resolved_at' => $row->resolved_at === null ? null : Carbon::parse($row->resolved_at, 'UTC')->toISOString(),
            'events' => array_map(fn (stdClass $event): array => [
                'id' => $event->id,
                'kind' => $event->kind,
                'actor_employee_id' => $event->actor_employee_id,
                'actor_name' => $event->actor_name,
                'actor_role' => $event->actor_role,
                'outcome_label' => $event->outcome_label,
                'notes' => $event->notes,
                'reason' => $event->reason,
                'occurred_at' => Carbon::parse($event->occurred_at, 'UTC')->toISOString(),
            ], $events),
        ];
    }
}
