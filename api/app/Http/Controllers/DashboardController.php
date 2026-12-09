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
        ]]);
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
