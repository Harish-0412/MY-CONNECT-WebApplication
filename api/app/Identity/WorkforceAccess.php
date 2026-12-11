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
        return config('identity.require_mfa')
            && in_array($employee->role, ['super_admin', 'branch_admin'], true);
    }

    public function permissions(stdClass $employee, bool $demo = false): array
    {
        $base = ['workspace.read', 'directory.read'];
        if ($demo) {
            return $base;
        }

        $allowed = $this->rolePermissions($employee->role);
        $accessPoints = $this->decodeJson($employee->access_points ?? null);
        if (is_array($accessPoints) && $accessPoints !== []) {
            $filtered = array_values(array_intersect($allowed, array_map('strval', $accessPoints)));
            $allowed = in_array('workspace.read', $filtered, true) ? $filtered : array_values(array_unique(array_merge(['workspace.read'], $filtered)));
        }
        if (in_array('telephony.call', $allowed, true)
            && ! empty($employee->manual_dial_enabled)) {
            $allowed[] = 'telephony.manual_dial';
        }
        $restrictions = $this->decodeJson($employee->restrictions ?? null);
        $denied = is_array($restrictions['denied_permissions'] ?? null)
            ? array_map('strval', $restrictions['denied_permissions'])
            : [];
        if ($denied !== []) {
            $allowed = array_values(array_diff($allowed, array_diff($denied, ['workspace.read'])));
        }

        return $allowed;
    }

    public function rolePermissions(string $role): array
    {
        $base = ['workspace.read', 'directory.read', 'crm.read', 'notification.read', 'schedule.read', 'telephony.read', 'telephony.call'];

        return array_merge($base, match ($role) {
            'super_admin' => ['structure.read', 'organization.manage', 'branches.manage', 'teams.manage',
                'workforce.manage', 'governance.manage', 'governance.audit.read', 'crm.intake',
                'crm.import', 'crm.assign', 'privacy.read', 'privacy.manage',
                'notification.manage', 'schedule.manage', 'workflow.override',
                'telephony.dispositions.resolve', 'telephony.tasks.manage'],
            'branch_admin' => ['structure.read', 'teams.manage', 'workforce.manage', 'crm.intake',
                'crm.import', 'crm.assign', 'privacy.read', 'privacy.manage',
                'notification.manage', 'schedule.manage', 'workflow.override',
                'telephony.dispositions.resolve', 'telephony.tasks.manage'],
            'team_leader' => ['structure.read', 'crm.assign', 'schedule.manage',
                'telephony.dispositions.resolve', 'telephony.tasks.manage'],
            default => [],
        });
    }

    public function allKnownPermissions(): array
    {
        return [...$this->rolePermissions('super_admin'), 'telephony.manual_dial'];
    }

    public function defaultRestrictions(string $role, ?string $branchName = null, ?string $teamName = null): array
    {
        $all = $this->allKnownPermissions();
        $allowed = $this->rolePermissions($role);
        $denied = array_values(array_diff($all, $allowed, ['telephony.manual_dial']));

        return match ($role) {
            'super_admin' => [
                'scope' => 'organization_wide',
                'mfa_required' => true,
                'denied_permissions' => [],
                'summary' => 'Organization-wide access; MFA required; full structure, workforce, governance, CRM, and telephony controls.',
            ],
            'branch_admin' => [
                'scope' => 'branch_only',
                'mfa_required' => true,
                'denied_permissions' => $denied,
                'summary' => ($branchName ? "Branch-scoped ($branchName); " : 'Branch-scoped; ').'MFA required; cannot create branches, manage Super Admins, or read cross-branch data.',
            ],
            'team_leader' => [
                'scope' => 'team_only',
                'mfa_required' => false,
                'denied_permissions' => $denied,
                'summary' => ($branchName || $teamName ? 'Team-scoped ('.implode(' / ', array_filter([$branchName, $teamName])).'); ' : 'Team-scoped; ').'Cannot manage organization structure, employees, CRM imports, or privacy requests.',
            ],
            default => [
                'scope' => 'own_work_only',
                'mfa_required' => false,
                'denied_permissions' => $denied,
                'summary' => ($branchName || $teamName ? 'Own-work only ('.implode(' / ', array_filter([$branchName, $teamName])).'); ' : 'Own-work only; ').'Limited to assigned leads, calls, schedules, and own directory profile.',
            ],
        };
    }

    private function decodeJson(mixed $value): mixed
    {
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function authorize(stdClass $employee, string $permission): stdClass
    {
        abort_unless(in_array($permission, $this->permissions($employee), true), 403);

        return $employee;
    }

    public function branches(stdClass $actor): Builder
    {
        return DB::table('branches')->where('organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn ($query) => $query->where('id', $actor->branch_id));
    }

    public function teams(stdClass $actor): Builder
    {
        return DB::table('teams')->whereIn('branch_id', $this->branches($actor)->select('id'))
            ->when($actor->team_id !== null, fn ($query) => $query->where('id', $actor->team_id));
    }

    public function departments(stdClass $actor): Builder
    {
        return DB::table('departments')->whereIn('branch_id', $this->branches($actor)->select('id'))
            ->when($actor->team_id !== null, fn ($query) => $query->whereIn('id', $this->teams($actor)->select('department_id')));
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
        return $this->scopeRows($query, $employee, 'employees.organization_id', 'employees.id', ['employees.']);
    }

    public function workforceEvents(stdClass $employee): Builder
    {
        return $this->scopeRows(DB::table('workforce_events'), $employee, 'organization_id', 'employee_id', ['previous_', 'next_']);
    }

    public function leads(stdClass $actor): Builder
    {
        return DB::table('crm_leads')->join('crm_contacts', 'crm_contacts.id', '=', 'crm_leads.contact_id')
            ->join('branches', 'branches.id', '=', 'crm_contacts.branch_id')
            ->whereIn('crm_contacts.branch_id', $this->branches($actor)->select('id'))
            ->when($actor->team_id !== null, fn ($query) => $query->where('crm_leads.team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn ($query) => $query->where('crm_leads.owner_id', $actor->id));
    }

    private function scopeRows(Builder $query, stdClass $employee, string $organization, string $person, array $memberships): Builder
    {
        $query->where($organization, $employee->organization_id);
        if ($employee->role === 'super_admin') {
            return $query;
        }
        if ($employee->role === 'employee') {
            return $query->where($person, $employee->id);
        }

        return $query->where(function (Builder $scope) use ($employee, $memberships): void {
            foreach ($memberships as $prefix) {
                $scope->orWhere(function (Builder $membership) use ($employee, $prefix): void {
                    $membership->where($prefix.'branch_id', $employee->branch_id);
                    if ($employee->role === 'team_leader') {
                        $membership->where($prefix.'team_id', $employee->team_id);
                    }
                });
            }
        });
    }
}
