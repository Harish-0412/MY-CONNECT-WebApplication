<?php

namespace App\Telephony;

use App\Identity\WorkforceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

final class AvailabilityService
{
    public const MANUAL_STATUSES = ['available', 'wrap_up', 'break', 'offline'];

    public const ALL_STATUSES = ['available', 'on_call', 'wrap_up', 'break', 'offline'];

    public const PRESENCE_TTL_SECONDS = 90;

    public function __construct(
        private WorkforceAccess $access,
        private TelephonySettingsService $settings,
    ) {}

    public function snapshotCacheKey(string $organizationId): string
    {
        return 'telephony:routing_snapshot:'.$organizationId;
    }

    public function invalidateRoutingSnapshot(string $organizationId): void
    {
        Cache::forget($this->snapshotCacheKey($organizationId));
    }

    /**
     * Bounded Redis/cache routing snapshot for fast inbound routing lookups.
     *
     * @return array<string, mixed>
     */
    public function routingSnapshot(string $organizationId): array
    {
        return Cache::remember($this->snapshotCacheKey($organizationId), now()->addMinutes(5), function () use ($organizationId): array {
            $now = CarbonImmutable::now('UTC');
            $rows = $this->employeePresenceRows($organizationId, null, $now);

            $byBranch = [];
            foreach ($rows as $row) {
                $branchKey = $row['branch_id'] ?? '_unassigned';
                $byBranch[$branchKey][] = [
                    'employee_id' => $row['employee_id'],
                    'name' => $row['name'],
                    'role' => $row['role'],
                    'branch_id' => $row['branch_id'],
                    'team_id' => $row['team_id'],
                    'extension' => $row['extension'],
                    'status' => $row['status'],
                    'routable' => $row['routable'],
                    'heartbeat_at' => $row['heartbeat_at'],
                ];
            }

            return [
                'organization_id' => $organizationId,
                'generated_at' => $now->toIso8601String(),
                'presence_ttl_seconds' => self::PRESENCE_TTL_SECONDS,
                'branches' => $byBranch,
            ];
        });
    }

    /**
     * Update current employee availability status or refresh heartbeat.
     *
     * @param  array{status?: ?string, heartbeat_only?: ?bool}  $input
     * @return array<string, mixed>
     */
    public function update(stdClass $actor, array $input): array
    {
        $this->access->authorize($actor, 'telephony.read');
        $now = CarbonImmutable::now('UTC');
        $heartbeatOnly = (bool) ($input['heartbeat_only'] ?? false);

        DB::transaction(function () use ($actor, $input, $heartbeatOnly, $now): void {
            $existing = DB::table('employee_availability')
                ->where('employee_id', $actor->id)
                ->lockForUpdate()
                ->first();

            $nextStatus = $heartbeatOnly
                ? ($existing?->status ?? 'available')
                : (string) ($input['status'] ?? ($existing?->status ?? 'available'));

            if ($existing === null) {
                DB::table('employee_availability')->insert([
                    'employee_id' => $actor->id,
                    'organization_id' => $actor->organization_id,
                    'branch_id' => $actor->branch_id,
                    'status' => $nextStatus,
                    'heartbeat_at' => $now->format('Y-m-d H:i:s.u'),
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
            } else {
                DB::table('employee_availability')
                    ->where('employee_id', $actor->id)
                    ->update([
                        'branch_id' => $actor->branch_id,
                        'status' => $nextStatus,
                        'heartbeat_at' => $now->format('Y-m-d H:i:s.u'),
                        'updated_at' => $now->format('Y-m-d H:i:s.u'),
                    ]);
            }
        }, 3);

        $this->invalidateRoutingSnapshot($actor->organization_id);

        return $this->myStatus($actor, $now);
    }

    /**
     * Scoped availability & live traffic overview for the Calling workspace and supervisors.
     *
     * @return array<string, mixed>
     */
    public function overview(stdClass $actor, ?string $branchFilter = null, ?string $statusFilter = null): array
    {
        $this->access->authorize($actor, 'telephony.read');
        $now = CarbonImmutable::now('UTC');

        $snapshot = $this->routingSnapshot($actor->organization_id);
        $resolvedSettings = $this->settings->resolvedForOrganization($actor->organization_id);
        $scopedRows = $this->employeePresenceRows($actor->organization_id, $actor, $now);

        $myRow = collect($scopedRows)->firstWhere('employee_id', $actor->id) ?? $this->myStatus($actor, $now);

        $filteredRoster = array_values(array_filter($scopedRows, function (array $row) use ($branchFilter, $statusFilter): bool {
            if ($branchFilter !== null && $branchFilter !== '' && $row['branch_id'] !== $branchFilter) {
                return false;
            }
            if ($statusFilter !== null && $statusFilter !== '' && $row['status'] !== $statusFilter) {
                return false;
            }

            return true;
        }));

        $traffic = $this->trafficSummary($actor, $resolvedSettings, $scopedRows);

        return [
            'my_availability' => $myRow,
            'traffic' => $traffic,
            'roster' => $actor->role === 'employee' ? [$myRow] : $filteredRoster,
            'snapshot' => [
                'generated_at' => $snapshot['generated_at'],
                'ttl_seconds' => self::PRESENCE_TTL_SECONDS,
                'branch_count' => count($traffic['branches']),
                'employee_count' => count($scopedRows),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function myStatus(stdClass $actor, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $rows = $this->employeePresenceRows($actor->organization_id, null, $now, $actor->id);

        return $rows[0] ?? [
            'employee_id' => $actor->id,
            'name' => '',
            'role' => $actor->role,
            'branch_id' => $actor->branch_id,
            'branch_name' => $actor->branch_name ?? null,
            'team_id' => $actor->team_id,
            'team_name' => $actor->team_name ?? null,
            'extension' => $actor->extension ?? null,
            'status' => 'offline',
            'stored_status' => 'offline',
            'on_call' => false,
            'stale' => true,
            'heartbeat_at' => null,
            'pending_dispositions' => 0,
            'endpoint_configured' => false,
            'routable' => false,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function employeePresenceRows(
        string $organizationId,
        ?stdClass $scopeActor,
        CarbonImmutable $now,
        ?string $onlyEmployeeId = null,
    ): array {
        $query = DB::table('employees')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('branches', 'branches.id', '=', 'employees.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'employees.team_id')
            ->leftJoin('employee_availability', 'employee_availability.employee_id', '=', 'employees.id')
            ->where('employees.organization_id', $organizationId)
            ->where('employees.active', true);

        if ($scopeActor !== null) {
            $this->access->directory($query, $scopeActor);
        }

        if ($onlyEmployeeId !== null) {
            $query->where('employees.id', $onlyEmployeeId);
        }

        $employees = $query
            ->orderBy('users.name')
            ->orderBy('employees.id')
            ->get([
                'employees.id',
                'users.name',
                'employees.role',
                'employees.branch_id',
                'branches.name as branch_name',
                'employees.team_id',
                'teams.name as team_name',
                'employees.extension',
                'employees.endpoint',
                'employee_availability.status as stored_status',
                'employee_availability.heartbeat_at',
            ]);

        if ($employees->isEmpty()) {
            return [];
        }

        $employeeIds = $employees->pluck('id')->all();

        $activeCalls = DB::table('call_sessions')
            ->where('organization_id', $organizationId)
            ->whereIn('employee_id', $employeeIds)
            ->where('state', '!=', 'terminal')
            ->pluck('id', 'employee_id')
            ->all();

        $activeAdmissions = DB::table('call_admissions')
            ->where('organization_id', $organizationId)
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
            ->pluck('call_session_id', 'employee_id')
            ->all();

        $pendingDispositions = DB::table('call_dispositions')
            ->where('organization_id', $organizationId)
            ->whereIn('accountable_employee_id', $employeeIds)
            ->where('status', 'pending')
            ->selectRaw('accountable_employee_id, count(*) as aggregate')
            ->groupBy('accountable_employee_id')
            ->pluck('aggregate', 'accountable_employee_id')
            ->all();

        $cutoff = $now->subSeconds(self::PRESENCE_TTL_SECONDS);

        return $employees->map(function (stdClass $row) use ($activeCalls, $activeAdmissions, $pendingDispositions, $cutoff): array {
            $onCall = isset($activeCalls[$row->id]) || isset($activeAdmissions[$row->id]);
            $storedStatus = in_array($row->stored_status, self::MANUAL_STATUSES, true)
                ? (string) $row->stored_status
                : 'offline';

            $heartbeat = $row->heartbeat_at !== null ? CarbonImmutable::parse($row->heartbeat_at, 'UTC') : null;
            $stale = $heartbeat === null || $heartbeat->lt($cutoff);

            $effectiveStatus = match (true) {
                $onCall => 'on_call',
                $stale => 'offline',
                default => $storedStatus,
            };

            $pendingCount = (int) ($pendingDispositions[$row->id] ?? 0);
            $endpointConfigured = $row->endpoint !== null;

            return [
                'employee_id' => $row->id,
                'name' => $row->name,
                'role' => $row->role,
                'branch_id' => $row->branch_id,
                'branch_name' => $row->branch_name,
                'team_id' => $row->team_id,
                'team_name' => $row->team_name,
                'extension' => $row->extension,
                'status' => $effectiveStatus,
                'stored_status' => $storedStatus,
                'on_call' => $onCall,
                'stale' => $stale,
                'heartbeat_at' => $row->heartbeat_at === null ? null : Carbon::parse($row->heartbeat_at, 'UTC')->toISOString(),
                'pending_dispositions' => $pendingCount,
                'endpoint_configured' => $endpointConfigured,
                'routable' => $effectiveStatus === 'available' && $endpointConfigured && $pendingCount === 0,
            ];
        })->all();
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<array<string, mixed>>  $scopedRows
     * @return array<string, mixed>
     */
    private function trafficSummary(stdClass $actor, array $settings, array $scopedRows): array
    {
        $limits = $settings['limits'];
        $accountMax = (int) $limits['account_max_concurrency'];
        $headroom = (int) $limits['reserved_inbound_headroom'];
        $branchMax = (int) $limits['branch_max_concurrency'];

        $activeOutbound = DB::table('call_admissions')
            ->where('organization_id', $actor->organization_id)
            ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
            ->count();

        $activeInbound = DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->where('direction', 'inbound')
            ->where('state', '!=', 'terminal')
            ->count();

        $outboundCeiling = max(0, $accountMax - $headroom);
        $outboundCapacity = max(0, $accountMax - max($headroom, $activeInbound));
        $totalActive = $activeOutbound + $activeInbound;

        $branches = $this->access->branches($actor)->orderBy('name')->get(['id', 'name']);
        $branchOutbound = DB::table('call_admissions')
            ->where('organization_id', $actor->organization_id)
            ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
            ->whereNotNull('branch_id')
            ->selectRaw('branch_id, count(*) as aggregate')
            ->groupBy('branch_id')
            ->pluck('aggregate', 'branch_id')
            ->all();

        $branchInbound = DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->where('direction', 'inbound')
            ->where('state', '!=', 'terminal')
            ->whereNotNull('branch_id')
            ->selectRaw('branch_id, count(*) as aggregate')
            ->groupBy('branch_id')
            ->pluck('aggregate', 'branch_id')
            ->all();

        $agentsByBranch = [];
        foreach ($scopedRows as $row) {
            $bId = (string) ($row['branch_id'] ?? '');
            if ($bId === '') {
                continue;
            }
            $agentsByBranch[$bId] ??= array_fill_keys(self::ALL_STATUSES, 0);
            $agentsByBranch[$bId][$row['status']] = ($agentsByBranch[$bId][$row['status']] ?? 0) + 1;
        }

        $branchUtilization = $branches->map(function (stdClass $branch) use ($branchOutbound, $branchInbound, $branchMax, $agentsByBranch): array {
            $out = (int) ($branchOutbound[$branch->id] ?? 0);
            $in = (int) ($branchInbound[$branch->id] ?? 0);
            $counts = $agentsByBranch[$branch->id] ?? [];

            return [
                'branch_id' => $branch->id,
                'branch_name' => $branch->name,
                'active_outbound' => $out,
                'active_inbound' => $in,
                'active_calls' => $out + $in,
                'branch_max_concurrency' => $branchMax,
                'available_agents' => (int) ($counts['available'] ?? 0),
                'on_call_agents' => (int) ($counts['on_call'] ?? 0),
                'wrap_up_agents' => (int) ($counts['wrap_up'] ?? 0),
                'break_agents' => (int) ($counts['break'] ?? 0),
                'offline_agents' => (int) ($counts['offline'] ?? 0),
            ];
        })->all();

        return [
            'provider' => $settings['provider'],
            'incoming_number' => $settings['incoming_number'],
            'outgoing_number' => $settings['outgoing_number'],
            'account_max_concurrency' => $accountMax,
            'reserved_inbound_headroom' => $headroom,
            'outbound_ceiling' => $outboundCeiling,
            'outbound_capacity' => $outboundCapacity,
            'active_outbound' => $activeOutbound,
            'active_inbound' => $activeInbound,
            'active_calls' => $totalActive,
            'inbound_headroom_free' => max(0, $accountMax - $totalActive),
            'outbound_slots_free' => max(0, $outboundCapacity - $activeOutbound),
            'branch_max_concurrency' => $branchMax,
            'branches' => $branchUtilization,
        ];
    }
}
