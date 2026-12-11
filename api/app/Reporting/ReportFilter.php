<?php

namespace App\Reporting;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ReportFilter
{
    public function __construct(
        public readonly string $organizationId,
        public readonly string $timezone,
        public readonly string $fromDate,
        public readonly string $toDate,
        public readonly CarbonImmutable $startUtc,
        public readonly CarbonImmutable $endUtc,
        public readonly string $granularity,
        public readonly ?string $branchId,
        public readonly ?string $departmentId,
        public readonly ?string $teamId,
        public readonly ?string $employeeId,
        public readonly ?string $campaignId,
        public readonly ?string $sourceId,
        public readonly ?string $direction,
        public readonly ?string $callStatus,
        public readonly ?string $stageId,
        public readonly ?string $dispositionId,
        public readonly string $sortBy,
        public readonly string $sortDir,
        public readonly int $page,
        public readonly int $perPage,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(stdClass $actor, array $input): self
    {
        $timezone = DB::table('organizations')->where('id', $actor->organization_id)->value('timezone') ?: 'UTC';
        $today = CarbonImmutable::now($timezone)->toDateString();
        $defaultFrom = CarbonImmutable::now($timezone)->subDays(13)->toDateString();

        $fromDate = (string) ($input['from'] ?? $defaultFrom);
        $toDate = (string) ($input['to'] ?? $today);
        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $startLocal = CarbonImmutable::parse($fromDate, $timezone)->startOfDay();
        $endLocal = CarbonImmutable::parse($toDate, $timezone)->addDay()->startOfDay();

        $branchId = isset($input['branch_id']) && $input['branch_id'] !== '' ? (string) $input['branch_id'] : null;
        $departmentId = isset($input['department_id']) && $input['department_id'] !== '' ? (string) $input['department_id'] : null;
        $teamId = isset($input['team_id']) && $input['team_id'] !== '' ? (string) $input['team_id'] : null;
        $employeeId = isset($input['employee_id']) && $input['employee_id'] !== '' ? (string) $input['employee_id'] : null;

        // Enforce role scope strictly on explicit filter inputs (never silently widen).
        if ($actor->branch_id !== null) {
            if ($branchId !== null && $branchId !== $actor->branch_id) {
                abort(403, 'Cannot query outside your assigned branch.');
            }
            $branchId = $actor->branch_id;
        }

        if ($actor->team_id !== null) {
            if ($teamId !== null && $teamId !== $actor->team_id) {
                abort(403, 'Cannot query outside your assigned team.');
            }
            $teamId = $actor->team_id;
        }

        if ($actor->role === 'employee') {
            if ($employeeId !== null && $employeeId !== $actor->id) {
                abort(403, 'Cannot query another employee\'s report.');
            }
            $employeeId = $actor->id;
        }

        if ($departmentId !== null) {
            $dept = DB::table('departments')
                ->join('branches', 'branches.id', '=', 'departments.branch_id')
                ->where('departments.id', $departmentId)
                ->where('branches.organization_id', $actor->organization_id)
                ->first(['departments.id', 'departments.branch_id']);
            if (! $dept) {
                abort(404, 'Department not found.');
            }
            if ($branchId !== null && $dept->branch_id !== $branchId) {
                abort(403, 'Department is outside your branch scope.');
            }
            $branchId ??= $dept->branch_id;
        }

        if ($teamId !== null && $actor->team_id === null) {
            $team = DB::table('teams')
                ->join('branches', 'branches.id', '=', 'teams.branch_id')
                ->where('teams.id', $teamId)
                ->where('branches.organization_id', $actor->organization_id)
                ->first(['teams.id', 'teams.branch_id', 'teams.department_id']);
            if (! $team) {
                abort(404, 'Team not found.');
            }
            if ($branchId !== null && $team->branch_id !== $branchId) {
                abort(403, 'Team is outside your branch scope.');
            }
            $branchId ??= $team->branch_id;
        }

        if ($employeeId !== null && $actor->role !== 'employee') {
            $target = DB::table('employees')
                ->where('id', $employeeId)
                ->where('organization_id', $actor->organization_id)
                ->first(['id', 'branch_id', 'team_id']);
            if (! $target) {
                abort(404, 'Employee not found.');
            }
            if ($branchId !== null && $target->branch_id !== $branchId) {
                abort(403, 'Employee is outside your branch scope.');
            }
            if ($teamId !== null && $target->team_id !== $teamId) {
                abort(403, 'Employee is outside your team scope.');
            }
        }

        return new self(
            organizationId: $actor->organization_id,
            timezone: $timezone,
            fromDate: $fromDate,
            toDate: $toDate,
            startUtc: $startLocal->utc(),
            endUtc: $endLocal->utc(),
            granularity: ($input['granularity'] ?? 'daily') === 'hourly' ? 'hourly' : 'daily',
            branchId: $branchId,
            departmentId: $departmentId,
            teamId: $teamId,
            employeeId: $employeeId,
            campaignId: isset($input['campaign_id']) && $input['campaign_id'] !== '' ? (string) $input['campaign_id'] : null,
            sourceId: isset($input['source_id']) && $input['source_id'] !== '' ? (string) $input['source_id'] : null,
            direction: isset($input['direction']) && $input['direction'] !== '' ? (string) $input['direction'] : null,
            callStatus: isset($input['call_status']) && $input['call_status'] !== '' ? (string) $input['call_status'] : null,
            stageId: isset($input['stage_id']) && $input['stage_id'] !== '' ? (string) $input['stage_id'] : null,
            dispositionId: isset($input['disposition_id']) && $input['disposition_id'] !== '' ? (string) $input['disposition_id'] : null,
            sortBy: (string) ($input['sort_by'] ?? 'date'),
            sortDir: strtolower((string) ($input['sort_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc',
            page: max(1, (int) ($input['page'] ?? 1)),
            perPage: min(100, max(1, (int) ($input['per_page'] ?? 25))),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'from' => $this->fromDate,
            'to' => $this->toDate,
            'timezone' => $this->timezone,
            'granularity' => $this->granularity,
            'branch_id' => $this->branchId,
            'department_id' => $this->departmentId,
            'team_id' => $this->teamId,
            'employee_id' => $this->employeeId,
            'campaign_id' => $this->campaignId,
            'source_id' => $this->sourceId,
            'direction' => $this->direction,
            'call_status' => $this->callStatus,
            'stage_id' => $this->stageId,
            'disposition_id' => $this->dispositionId,
        ];
    }
}
