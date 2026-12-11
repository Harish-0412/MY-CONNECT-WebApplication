<?php

namespace App\Http\Controllers;

use App\Identity\WorkforceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DashboardController
{
    private const ACTIVITY_DAYS = 14;

    public function __construct(private WorkforceAccess $access) {}

    public function __invoke(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request->attributes->get('workforce.employee'), 'crm.read');
        $directory = $this->access->directory(DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id'), $actor);
        $roles = $directory->select('employees.role')->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN employees.active = ? AND users.email_verified_at IS NOT NULL THEN 1 ELSE 0 END) AS active', [true])
            ->selectRaw('SUM(CASE WHEN employees.active = ? AND users.email_verified_at IS NULL THEN 1 ELSE 0 END) AS invited', [true])
            ->groupBy('employees.role')->get()->keyBy('role');
        $leads = $this->access->leads($actor);
        $timezone = DB::table('organizations')->where('id', $actor->organization_id)->value('timezone');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $total = (int) $roles->sum('total');
        $active = (int) $roles->sum('active');
        $invited = (int) $roles->sum('invited');
        $operations = $this->operations($actor, $today, $invited);

        return response()->json(['data' => [
            'timezone' => $timezone,
            'people' => [
                'total' => $total,
                'active' => $active,
                'invited' => $invited,
                'offboarded' => $total - $active - $invited,
                'roles' => $roles->map(fn ($row) => ['role' => $row->role, 'total' => (int) $row->total])->values(),
            ],
            'structure' => in_array('structure.read', $this->access->permissions($actor), true) ? [
                'branches' => $this->access->branches($actor)->count(),
                'departments' => $this->access->departments($actor)->count(),
                'teams' => $this->access->teams($actor)->count(),
            ] : null,
            'enquiries' => [
                'total' => (clone $leads)->count(),
                'contacts' => (clone $leads)->distinct()->count('crm_leads.contact_id'),
                'activity' => $this->activity(clone $leads, $today),
                'recent' => $leads->orderByDesc('crm_leads.created_at')->orderByDesc('crm_leads.id')->limit(6)
                    ->get(['crm_leads.id', 'crm_leads.title', 'crm_leads.created_at', 'branches.name as branch'])
                    ->map(fn ($row) => [
                        'id' => $row->id,
                        'title' => $row->title,
                        'branch' => $row->branch,
                        'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->toISOString(),
                    ]),
            ],
            'operations' => $operations,
        ]]);
    }

    private function operations(object $actor, CarbonImmutable $today, int $invitedCount): array
    {
        $permissions = $this->access->permissions($actor);
        $canReadTelephony = in_array('telephony.read', $permissions, true);
        $canReadStructure = in_array('structure.read', $permissions, true);
        $canManageWorkforce = in_array('workforce.manage', $permissions, true);
        $canReadPrivacy = in_array('privacy.read', $permissions, true);
        $canReadAudit = in_array('governance.audit.read', $permissions, true);
        $canReadNotifications = in_array('notification.read', $permissions, true);

        $now = CarbonImmutable::now('UTC');
        $todayStartUtc = $today->utc()->format('Y-m-d H:i:s.u');
        $tomorrow = $today->addDay()->utc()->format('Y-m-d H:i:s.u');
        $instant = $now->format('Y-m-d H:i:s.u');
        $leads = $this->access->leads($actor);
        $tasks = DB::table('tasks')->where('tasks.organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('tasks.branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn (Builder $q) => $q->where('tasks.team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn (Builder $q) => $q->where('tasks.assigned_employee_id', $actor->id));
        $calls = DB::table('call_sessions')->where('call_sessions.organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('call_sessions.branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn (Builder $q) => $q->where('call_sessions.team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn (Builder $q) => $q->where('call_sessions.employee_id', $actor->id));
        $dispositions = DB::table('call_dispositions')->where('call_dispositions.organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('call_dispositions.branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn (Builder $q) => $q->where('call_dispositions.team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn (Builder $q) => $q->where('call_dispositions.accountable_employee_id', $actor->id));
        $openTasks = (clone $tasks)->whereIn('tasks.status', ['open', 'escalated'])
            ->whereIn('tasks.kind', ['follow_up', 'missed_call_callback']);

        $activeCallsCount = $canReadTelephony ? (clone $calls)->where('call_sessions.state', '!=', 'terminal')->count() : 0;
        $pendingDispositionsCount = $canReadTelephony ? (clone $dispositions)->where('call_dispositions.status', 'pending')->count() : 0;

        return [
            'leads_in_scope' => (clone $leads)->count(),
            'unassigned_leads' => $actor->role === 'employee' ? 0 : (clone $leads)->whereNull('crm_leads.owner_id')->count(),
            'tasks_due_today' => $canReadTelephony ? (clone $openTasks)->where('tasks.due_at', '<', $tomorrow)->where('tasks.due_at', '>=', $instant)->count() : 0,
            'overdue_tasks' => $canReadTelephony ? (clone $openTasks)->where('tasks.due_at', '<', $instant)->count() : 0,
            'active_calls' => $activeCallsCount,
            'pending_dispositions' => $pendingDispositionsCount,
            'leads' => (clone $leads)->orderByDesc('crm_leads.created_at')->orderByDesc('crm_leads.id')->limit(5)
                ->get(['crm_leads.id', 'crm_leads.title', 'crm_leads.created_at', 'crm_leads.owner_name',
                    'crm_contacts.id as contact_id', 'crm_contacts.name as contact_name', 'branches.name as branch'])
                ->map(fn ($row) => ['id' => $row->id, 'title' => $row->title, 'owner_name' => $row->owner_name,
                    'contact_id' => $row->contact_id, 'contact_name' => $row->contact_name,
                    'branch' => $row->branch, 'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->toISOString()])->all(),
            'tasks' => $canReadTelephony ? (clone $openTasks)
                ->leftJoin('employees as task_emp', 'task_emp.id', '=', 'tasks.assigned_employee_id')
                ->leftJoin('users as task_user', 'task_user.id', '=', 'task_emp.user_id')
                ->leftJoin('crm_contacts as task_contact', 'task_contact.id', '=', 'tasks.contact_id')
                ->orderBy('tasks.due_at')->orderBy('tasks.id')->limit(5)
                ->get(['tasks.id', 'tasks.title', 'tasks.kind', 'tasks.due_at', 'tasks.assigned_employee_id',
                    'task_user.name as assigned_employee_name', 'tasks.status', 'tasks.lead_id', 'task_contact.name as contact_name'])
                ->map(fn ($row) => ['id' => $row->id, 'title' => $row->title, 'kind' => $row->kind,
                    'due_at' => CarbonImmutable::parse($row->due_at, 'UTC')->toISOString(),
                    'is_overdue' => CarbonImmutable::parse($row->due_at, 'UTC')->lt($now),
                    'assigned_employee_id' => $row->assigned_employee_id,
                    'assigned_employee_name' => $row->assigned_employee_name,
                    'status' => $row->status,
                    'lead_id' => $row->lead_id,
                    'contact_name' => $row->contact_name])->all() : [],
            'recent_calls' => $canReadTelephony ? (clone $calls)
                ->leftJoin('crm_leads as call_lead', 'call_lead.id', '=', 'call_sessions.lead_id')
                ->leftJoin('employees as call_emp', 'call_emp.id', '=', 'call_sessions.employee_id')
                ->leftJoin('users as call_user', 'call_user.id', '=', 'call_emp.user_id')
                ->leftJoin('call_dispositions as call_disp', 'call_disp.call_session_id', '=', 'call_sessions.id')
                ->where('call_sessions.state', 'terminal')->orderByDesc('call_sessions.ended_at')->orderByDesc('call_sessions.id')->limit(5)
                ->get(['call_sessions.id', 'call_sessions.destination_masked', 'call_sessions.terminal_outcome',
                    'call_sessions.ended_at', 'call_sessions.requested_at', 'call_sessions.duration_seconds',
                    'call_sessions.lead_id', 'call_lead.title as lead_title', 'call_user.name as employee_name',
                    'call_disp.status as disposition_status'])
                ->map(fn ($row) => ['id' => $row->id, 'destination_masked' => $row->destination_masked,
                    'outcome' => $row->terminal_outcome,
                    'ended_at' => CarbonImmutable::parse($row->ended_at ?? $row->requested_at, 'UTC')->toISOString(),
                    'duration_seconds' => $row->duration_seconds,
                    'lead_id' => $row->lead_id,
                    'lead_title' => $row->lead_title,
                    'employee_name' => $row->employee_name,
                    'disposition_status' => $row->disposition_status])->all() : [],
            'calling_health' => $canReadTelephony ? [
                'calls_today' => (clone $calls)->where('call_sessions.requested_at', '>=', $todayStartUtc)->count(),
                'answered_today' => (clone $calls)->where('call_sessions.requested_at', '>=', $todayStartUtc)
                    ->where('call_sessions.terminal_outcome', 'completed')->count(),
                'missed_or_failed_today' => (clone $calls)->where('call_sessions.requested_at', '>=', $todayStartUtc)
                    ->whereIn('call_sessions.terminal_outcome', ['missed', 'no_answer', 'failed', 'busy', 'cancelled'])->count(),
                'active_calls' => $activeCallsCount,
                'pending_dispositions' => $pendingDispositionsCount,
            ] : [
                'calls_today' => 0,
                'answered_today' => 0,
                'missed_or_failed_today' => 0,
                'active_calls' => 0,
                'pending_dispositions' => 0,
            ],
            'alerts' => [
                'pending_invitations' => $canManageWorkforce ? $invitedCount : 0,
                'open_privacy_requests' => $canReadPrivacy
                    ? DB::table('crm_privacy_requests')
                        ->whereIn('branch_id', $this->access->branches($actor)->select('id'))
                        ->whereNotIn('status', ['fulfilled', 'rejected'])
                        ->count()
                    : 0,
                'recent_audit_count' => $canReadAudit
                    ? DB::table('privileged_audit')
                        ->where('organization_id', $actor->organization_id)
                        ->where('occurred_at', '>=', $now->subDays(7)->format('Y-m-d H:i:s.u'))
                        ->count()
                    : 0,
                'recent_audit' => $canReadAudit
                    ? DB::table('privileged_audit')
                        ->where('organization_id', $actor->organization_id)
                        ->orderByDesc('id')->limit(4)
                        ->get(['entry_key', 'actor_role', 'action', 'structure_type', 'target_employee_id', 'reason', 'occurred_at'])
                        ->map(fn ($row) => [
                            'id' => $row->entry_key,
                            'actor_role' => $row->actor_role,
                            'action' => $row->action,
                            'target_type' => $row->structure_type ?? 'employee',
                            'reason' => $row->reason,
                            'occurred_at' => CarbonImmutable::parse($row->occurred_at, 'UTC')->toISOString(),
                        ])->all()
                    : [],
                'unread_notifications' => $canReadNotifications
                    ? DB::table('notifications')
                        ->where('organization_id', $actor->organization_id)
                        ->where('recipient_employee_id', $actor->id)
                        ->whereNull('read_at')
                        ->whereIn('status', ['pending', 'delivered', 'escalated'])
                        ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $instant))
                        ->count()
                    : 0,
                'recent_notifications' => $canReadNotifications
                    ? DB::table('notifications')
                        ->where('organization_id', $actor->organization_id)
                        ->where('recipient_employee_id', $actor->id)
                        ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $instant))
                        ->orderByDesc('created_at')->orderByDesc('id')->limit(3)
                        ->get(['notification_key', 'title', 'category', 'action_url', 'read_at', 'created_at'])
                        ->map(fn ($row) => [
                            'id' => $row->notification_key,
                            'title' => $row->title,
                            'category' => $row->category,
                            'action_url' => $row->action_url,
                            'unread' => $row->read_at === null,
                            'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->toISOString(),
                        ])->all()
                    : [],
            ],
            'breakdowns' => [
                'branches' => $actor->role === 'super_admin' && $canReadStructure
                    ? $this->branchBreakdown($actor, $todayStartUtc, $instant, $canReadTelephony)
                    : [],
                'teams' => in_array($actor->role, ['super_admin', 'branch_admin'], true) && $canReadStructure
                    ? $this->teamBreakdown($actor, $instant, $canReadTelephony)
                    : [],
                'members' => in_array($actor->role, ['team_leader', 'branch_admin'], true)
                    ? $this->memberBreakdown($actor, $todayStartUtc, $instant, $canReadTelephony)
                    : [],
            ],
        ];
    }

    private function branchBreakdown(object $actor, string $todayStartUtc, string $instant, bool $canReadTelephony): array
    {
        $branches = $this->access->branches($actor)->orderBy('name')->get(['id', 'name']);
        if ($branches->isEmpty()) {
            return [];
        }
        $leadsByBranch = DB::table('crm_leads')
            ->join('crm_contacts', 'crm_contacts.id', '=', 'crm_leads.contact_id')
            ->whereIn('crm_contacts.branch_id', $branches->pluck('id'))
            ->selectRaw('crm_contacts.branch_id, COUNT(*) as total, SUM(CASE WHEN crm_leads.owner_id IS NULL THEN 1 ELSE 0 END) as unassigned')
            ->groupBy('crm_contacts.branch_id')->get()->keyBy('branch_id');
        $staffByBranch = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.organization_id', $actor->organization_id)
            ->where('employees.active', true)
            ->whereIn('employees.branch_id', $branches->pluck('id'))
            ->selectRaw('employees.branch_id, SUM(CASE WHEN users.email_verified_at IS NOT NULL THEN 1 ELSE 0 END) as active, SUM(CASE WHEN users.email_verified_at IS NULL THEN 1 ELSE 0 END) as invited')
            ->groupBy('employees.branch_id')->get()->keyBy('branch_id');
        $overdueByBranch = $canReadTelephony
            ? DB::table('tasks')->where('organization_id', $actor->organization_id)
                ->whereIn('status', ['open', 'escalated'])->whereIn('kind', ['follow_up', 'missed_call_callback'])
                ->where('due_at', '<', $instant)->whereNotNull('branch_id')
                ->selectRaw('branch_id, COUNT(*) as aggregate')->groupBy('branch_id')->pluck('aggregate', 'branch_id')->all()
            : [];
        $callsByBranch = $canReadTelephony
            ? DB::table('call_sessions')->where('organization_id', $actor->organization_id)->whereNotNull('branch_id')
                ->selectRaw("branch_id, SUM(CASE WHEN state != 'terminal' THEN 1 ELSE 0 END) as active, SUM(CASE WHEN requested_at >= ? THEN 1 ELSE 0 END) as today, SUM(CASE WHEN requested_at >= ? AND terminal_outcome = 'completed' THEN 1 ELSE 0 END) as answered", [$todayStartUtc, $todayStartUtc])
                ->groupBy('branch_id')->get()->keyBy('branch_id')
            : collect();
        $pendingDispByBranch = $canReadTelephony
            ? DB::table('call_dispositions')->where('organization_id', $actor->organization_id)
                ->where('status', 'pending')->whereNotNull('branch_id')
                ->selectRaw('branch_id, COUNT(*) as aggregate')->groupBy('branch_id')->pluck('aggregate', 'branch_id')->all()
            : [];

        return $branches->map(function ($branch) use ($leadsByBranch, $staffByBranch, $overdueByBranch, $callsByBranch, $pendingDispByBranch): array {
            $leads = $leadsByBranch->get($branch->id);
            $staff = $staffByBranch->get($branch->id);
            $calls = $callsByBranch->get($branch->id);

            return [
                'id' => $branch->id,
                'name' => $branch->name,
                'leads_total' => (int) ($leads->total ?? 0),
                'unassigned_leads' => (int) ($leads->unassigned ?? 0),
                'overdue_tasks' => (int) ($overdueByBranch[$branch->id] ?? 0),
                'active_calls' => (int) ($calls->active ?? 0),
                'calls_today' => (int) ($calls->today ?? 0),
                'answered_today' => (int) ($calls->answered ?? 0),
                'pending_dispositions' => (int) ($pendingDispByBranch[$branch->id] ?? 0),
                'active_staff' => (int) ($staff->active ?? 0),
                'invited_staff' => (int) ($staff->invited ?? 0),
            ];
        })->all();
    }

    private function teamBreakdown(object $actor, string $instant, bool $canReadTelephony): array
    {
        $teams = $this->access->teams($actor)->orderBy('name')->get(['id', 'name', 'branch_id']);
        if ($teams->isEmpty()) {
            return [];
        }
        $teamIds = $teams->pluck('id');
        $membersByTeam = DB::table('employees')->where('organization_id', $actor->organization_id)
            ->where('active', true)->whereIn('team_id', $teamIds)
            ->selectRaw('team_id, COUNT(*) as aggregate')->groupBy('team_id')->pluck('aggregate', 'team_id')->all();
        $leadsByTeam = DB::table('crm_leads')->whereIn('team_id', $teamIds)
            ->selectRaw('team_id, COUNT(*) as total, SUM(CASE WHEN owner_id IS NULL THEN 1 ELSE 0 END) as unassigned')
            ->groupBy('team_id')->get()->keyBy('team_id');
        $overdueByTeam = $canReadTelephony
            ? DB::table('tasks')->where('organization_id', $actor->organization_id)
                ->whereIn('status', ['open', 'escalated'])->whereIn('kind', ['follow_up', 'missed_call_callback'])
                ->where('due_at', '<', $instant)->whereIn('team_id', $teamIds)
                ->selectRaw('team_id, COUNT(*) as aggregate')->groupBy('team_id')->pluck('aggregate', 'team_id')->all()
            : [];
        $activeCallsByTeam = $canReadTelephony
            ? DB::table('call_sessions')->where('organization_id', $actor->organization_id)
                ->where('state', '!=', 'terminal')->whereIn('team_id', $teamIds)
                ->selectRaw('team_id, COUNT(*) as aggregate')->groupBy('team_id')->pluck('aggregate', 'team_id')->all()
            : [];
        $pendingDispByTeam = $canReadTelephony
            ? DB::table('call_dispositions')->where('organization_id', $actor->organization_id)
                ->where('status', 'pending')->whereIn('team_id', $teamIds)
                ->selectRaw('team_id, COUNT(*) as aggregate')->groupBy('team_id')->pluck('aggregate', 'team_id')->all()
            : [];

        return $teams->map(function ($team) use ($membersByTeam, $leadsByTeam, $overdueByTeam, $activeCallsByTeam, $pendingDispByTeam): array {
            $leads = $leadsByTeam->get($team->id);

            return [
                'id' => $team->id,
                'name' => $team->name,
                'branch_id' => $team->branch_id,
                'member_count' => (int) ($membersByTeam[$team->id] ?? 0),
                'leads_total' => (int) ($leads->total ?? 0),
                'unassigned_leads' => (int) ($leads->unassigned ?? 0),
                'overdue_tasks' => (int) ($overdueByTeam[$team->id] ?? 0),
                'active_calls' => (int) ($activeCallsByTeam[$team->id] ?? 0),
                'pending_dispositions' => (int) ($pendingDispByTeam[$team->id] ?? 0),
            ];
        })->all();
    }

    private function memberBreakdown(object $actor, string $todayStartUtc, string $instant, bool $canReadTelephony): array
    {
        $members = $this->access->directory(
            DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id'),
            $actor
        )->where('employees.active', true)
            ->whereIn('employees.role', ['employee', 'team_leader'])
            ->orderBy('users.name')->orderBy('employees.id')
            ->get(['employees.id', 'users.name', 'employees.role', 'employees.team_id']);
        if ($members->isEmpty()) {
            return [];
        }
        $memberIds = $members->pluck('id');
        $leadsByOwner = $this->access->leads($actor)->whereIn('crm_leads.owner_id', $memberIds)
            ->selectRaw('crm_leads.owner_id, COUNT(*) as aggregate')
            ->groupBy('crm_leads.owner_id')->pluck('aggregate', 'owner_id')->all();
        $tasksByOwner = $canReadTelephony
            ? DB::table('tasks')->where('organization_id', $actor->organization_id)
                ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $actor->branch_id))
                ->when($actor->team_id !== null, fn (Builder $q) => $q->where('team_id', $actor->team_id))
                ->whereIn('assigned_employee_id', $memberIds)
                ->whereIn('status', ['open', 'escalated'])->whereIn('kind', ['follow_up', 'missed_call_callback'])
                ->selectRaw('assigned_employee_id, COUNT(*) as open_count, SUM(CASE WHEN due_at < ? THEN 1 ELSE 0 END) as overdue_count', [$instant])
                ->groupBy('assigned_employee_id')->get()->keyBy('assigned_employee_id')
            : collect();
        $pendingDispByOwner = $canReadTelephony
            ? DB::table('call_dispositions')->where('organization_id', $actor->organization_id)
                ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $actor->branch_id))
                ->when($actor->team_id !== null, fn (Builder $q) => $q->where('team_id', $actor->team_id))
                ->where('status', 'pending')->whereIn('accountable_employee_id', $memberIds)
                ->selectRaw('accountable_employee_id, COUNT(*) as aggregate')
                ->groupBy('accountable_employee_id')->pluck('aggregate', 'accountable_employee_id')->all()
            : [];
        $callsByOwner = $canReadTelephony
            ? DB::table('call_sessions')->where('organization_id', $actor->organization_id)
                ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $actor->branch_id))
                ->when($actor->team_id !== null, fn (Builder $q) => $q->where('team_id', $actor->team_id))
                ->whereIn('employee_id', $memberIds)->where('requested_at', '>=', $todayStartUtc)
                ->selectRaw("employee_id, COUNT(*) as today_count, SUM(CASE WHEN terminal_outcome = 'completed' THEN 1 ELSE 0 END) as answered_count")
                ->groupBy('employee_id')->get()->keyBy('employee_id')
            : collect();

        return $members->map(function ($member) use ($leadsByOwner, $tasksByOwner, $pendingDispByOwner, $callsByOwner): array {
            $tasks = $tasksByOwner->get($member->id);
            $calls = $callsByOwner->get($member->id);

            return [
                'employee_id' => $member->id,
                'name' => $member->name,
                'role' => $member->role,
                'team_id' => $member->team_id,
                'assigned_leads' => (int) ($leadsByOwner[$member->id] ?? 0),
                'open_tasks' => (int) ($tasks->open_count ?? 0),
                'overdue_tasks' => (int) ($tasks->overdue_count ?? 0),
                'pending_dispositions' => (int) ($pendingDispByOwner[$member->id] ?? 0),
                'calls_today' => (int) ($calls->today_count ?? 0),
                'answered_today' => (int) ($calls->answered_count ?? 0),
            ];
        })->all();
    }

    private function activity(Builder $leads, CarbonImmutable $today): array
    {
        $start = $today->subDays(self::ACTIVITY_DAYS - 1);
        $leads->where('crm_leads.created_at', '>=', $start->utc())
            ->where('crm_leads.created_at', '<', $today->addDay()->utc());
        $days = [];

        for ($offset = 0; $offset < self::ACTIVITY_DAYS; $offset++) {
            $day = $start->addDays($offset);
            $days[] = $day->toDateString();
            $leads->selectRaw('COUNT(CASE WHEN crm_leads.created_at >= ? AND crm_leads.created_at < ? THEN 1 END) AS day_'.$offset,
                [$day->utc(), $day->addDay()->utc()]);
        }

        $counts = $leads->first();

        return array_map(fn ($day, $offset) => ['date' => $day, 'count' => (int) $counts->{'day_'.$offset}], $days, array_keys($days));
    }
}
