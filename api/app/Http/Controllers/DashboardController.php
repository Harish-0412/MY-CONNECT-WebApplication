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
        $operations = $this->operations($actor, $today);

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

    private function operations(object $actor, CarbonImmutable $today): array
    {
        $canReadTelephony = in_array('telephony.read', $this->access->permissions($actor), true);
        $now = CarbonImmutable::now('UTC');
        $tomorrow = $today->addDay()->utc()->format('Y-m-d H:i:s.u');
        $instant = $now->format('Y-m-d H:i:s.u');
        $leads = $this->access->leads($actor);
        $tasks = DB::table('tasks')->where('organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn (Builder $q) => $q->where('team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn (Builder $q) => $q->where('assigned_employee_id', $actor->id));
        $calls = DB::table('call_sessions')->where('organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn (Builder $q) => $q->where('team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn (Builder $q) => $q->where('employee_id', $actor->id));
        $dispositions = DB::table('call_dispositions')->where('organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn (Builder $q) => $q->where('team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn (Builder $q) => $q->where('accountable_employee_id', $actor->id));
        $openTasks = (clone $tasks)->whereIn('status', ['open', 'escalated'])
            ->whereIn('kind', ['follow_up', 'missed_call_callback']);

        return [
            'leads_in_scope' => (clone $leads)->count(),
            'unassigned_leads' => $actor->role === 'employee' ? 0 : (clone $leads)->whereNull('crm_leads.owner_id')->count(),
            'tasks_due_today' => $canReadTelephony ? (clone $openTasks)->where('due_at', '<', $tomorrow)->where('due_at', '>=', $instant)->count() : 0,
            'overdue_tasks' => $canReadTelephony ? (clone $openTasks)->where('due_at', '<', $instant)->count() : 0,
            'active_calls' => $canReadTelephony ? (clone $calls)->where('state', '!=', 'terminal')->count() : 0,
            'pending_dispositions' => $canReadTelephony ? (clone $dispositions)->where('status', 'pending')->count() : 0,
            'leads' => (clone $leads)->orderByDesc('crm_leads.created_at')->orderByDesc('crm_leads.id')->limit(5)
                ->get(['crm_leads.id', 'crm_leads.title', 'crm_leads.created_at', 'crm_leads.owner_name', 'branches.name as branch'])
                ->map(fn ($row) => ['id' => $row->id, 'title' => $row->title, 'owner_name' => $row->owner_name,
                    'branch' => $row->branch, 'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->toISOString()])->all(),
            'tasks' => $canReadTelephony ? (clone $openTasks)->orderBy('due_at')->orderBy('id')->limit(5)
                ->get(['id', 'title', 'kind', 'due_at', 'assigned_employee_id', 'status'])
                ->map(fn ($row) => ['id' => $row->id, 'title' => $row->title, 'kind' => $row->kind,
                    'due_at' => CarbonImmutable::parse($row->due_at, 'UTC')->toISOString(),
                    'assigned_employee_id' => $row->assigned_employee_id, 'status' => $row->status])->all() : [],
            'recent_calls' => $canReadTelephony ? (clone $calls)->where('state', 'terminal')->orderByDesc('ended_at')->orderByDesc('id')->limit(5)
                ->get(['id', 'destination_masked', 'terminal_outcome', 'ended_at', 'requested_at', 'duration_seconds'])
                ->map(fn ($row) => ['id' => $row->id, 'destination_masked' => $row->destination_masked,
                    'outcome' => $row->terminal_outcome, 'ended_at' => CarbonImmutable::parse($row->ended_at ?? $row->requested_at, 'UTC')->toISOString(),
                    'duration_seconds' => $row->duration_seconds])->all() : [],
        ];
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
