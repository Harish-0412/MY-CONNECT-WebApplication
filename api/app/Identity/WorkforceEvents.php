<?php

namespace App\Identity;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class WorkforceEvents
{
    public const OFFBOARDED = 'employee.offboarded';

    public const SCOPE_CHANGED = 'employee.scope_changed';

    // Writers hold the organization's lock until commit, preserving its event order.
    public function append(stdClass $actor, stdClass $previous, ?array $next, string $type, int $version): void
    {
        DB::table('workforce_events')->insert([
            'event_key' => (string) Str::ulid(),
            'organization_id' => $previous->organization_id,
            'employee_id' => $previous->id,
            'previous_branch_id' => $previous->branch_id,
            'previous_team_id' => $previous->team_id,
            'next_branch_id' => $next['branch_id'] ?? null,
            'next_team_id' => $next['team_id'] ?? null,
            'type' => $type,
            'payload' => json_encode([
                'actor_employee_id' => $actor->id,
                'previous_role' => $previous->role,
                'next_role' => $next['role'] ?? null,
                'session_version' => $version,
                'extension' => $previous->extension,
                'active' => $next !== null,
            ], JSON_THROW_ON_ERROR),
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function visibleTo(stdClass $employee): Builder
    {
        $query = DB::table('workforce_events')->where('organization_id', $employee->organization_id);

        return match ($employee->role) {
            'super_admin' => $query,
            'branch_admin' => $this->inMembership($query, $employee->branch_id, null),
            'team_leader' => $this->inMembership($query, $employee->branch_id, $employee->team_id),
            'employee' => $query->where('employee_id', $employee->id),
        };
    }

    private function inMembership(Builder $query, string $branch, ?string $team): Builder
    {
        return $query->where(function (Builder $scope) use ($branch, $team): void {
            foreach (['previous', 'next'] as $side) {
                $scope->orWhere(function (Builder $membership) use ($side, $branch, $team): void {
                    $membership->where($side.'_branch_id', $branch);
                    if ($team !== null) {
                        $membership->where($side.'_team_id', $team);
                    }
                });
            }
        });
    }
}
