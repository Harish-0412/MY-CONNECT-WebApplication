<?php

namespace App\Identity;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class WorkforceAccess
{
    public function employee(User $user): ?stdClass
    {
        return DB::table('employees')
            ->join('organizations', 'organizations.id', '=', 'employees.organization_id')
            ->leftJoin('branches', 'branches.id', '=', 'employees.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'employees.team_id')
            ->where('employees.user_id', $user->id)
            ->first(['employees.*', 'organizations.name as organization_name',
                'branches.name as branch_name', 'teams.name as team_name']);
    }

    public function current(User $user): stdClass
    {
        $employee = $this->employee($user);
        abort_unless($employee?->active && $this->validScope($employee), 403);

        return $employee;
    }

    // Mutations that change access or write workforce events serialize per organization.
    public function lockActor(User $user): stdClass
    {
        $organization = DB::table('employees')->where('user_id', $user->id)->value('organization_id');
        abort_unless($organization && DB::table('organizations')->where('id', $organization)->lockForUpdate()->first(), 403);
        $employee = DB::table('employees')->where('user_id', $user->id)
            ->where('organization_id', $organization)->lockForUpdate()->first();
        $version = User::whereKey($user->id)->lockForUpdate()->value('session_version');
        abort_unless($version !== null && (int) $version === $user->session_version, 401);
        abort_unless($employee?->active && $this->validScope($employee), 403);

        return $employee;
    }

    public function validScope(stdClass $employee): bool
    {
        return match ($employee->role) {
            'super_admin' => $employee->branch_id === null && $employee->team_id === null,
            'branch_admin' => $employee->branch_id !== null && $employee->team_id === null,
            'employee', 'team_leader' => $employee->branch_id !== null && $employee->team_id !== null,
            default => false,
        };
    }

    public function requiresMfa(stdClass $employee): bool
    {
        return in_array($employee->role, ['super_admin', 'branch_admin'], true);
    }

    public function manageableRoles(stdClass $employee): array
    {
        return match ($employee->role) {
            'super_admin' => ['branch_admin', 'team_leader', 'employee'],
            'branch_admin' => ['team_leader', 'employee'],
            default => [],
        };
    }

    public function requiresTeam(string $role): bool
    {
        return in_array($role, ['team_leader', 'employee'], true);
    }

    public function directory(Builder $query, stdClass $employee): Builder
    {
        $query->where('employees.organization_id', $employee->organization_id);

        return match ($employee->role) {
            'super_admin' => $query,
            'branch_admin' => $query->where('employees.branch_id', $employee->branch_id),
            'team_leader' => $query->where('employees.branch_id', $employee->branch_id)
                ->where('employees.team_id', $employee->team_id),
            'employee' => $query->where('employees.id', $employee->id),
        };
    }
}
