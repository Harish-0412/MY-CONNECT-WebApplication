<?php

namespace App\Identity;

use App\Crm\AssignmentEngine;
use App\Models\User;
use App\Telephony\AvailabilityService;
use App\Telephony\DispositionService;
use App\Workflow\FcmService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class EmployeeLifecycle
{
    public function __construct(
        private WorkforceAccess $access,
        private InvitationService $invitations,
        private WorkforceEvents $events,
        private PrivilegedAudit $audit,
    ) {}

    public function invite(User $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input): array {
            $manager = $this->lockManager($actor);
            $scope = $this->validateScope($manager, $input);

            $created = $this->createPending($manager->organization_id, $input['name'], $input['email'], $scope);
            $target = (object) (['id' => $created['id'], 'organization_id' => $manager->organization_id] + $scope);
            $this->audit->record($manager, $target, 'employee.invited', 'Employee onboarding');
            $organizationId = $manager->organization_id;
            DB::afterCommit(fn () => app(AvailabilityService::class)->invalidateRoutingSnapshot($organizationId));

            return $created;
        }, 3);
    }

    public function update(User $actor, string $id, array $input): void
    {
        DB::transaction(function () use ($actor, $id, $input): void {
            $manager = $this->lockManager($actor);
            $employee = $this->managed($manager, $id, lock: true);
            $this->checkRevision($employee, $input['revision']);
            $scope = $this->validateScope($manager, $input);
            if (! array_key_exists('manual_dial_enabled', $input)) {
                $scope['manual_dial_enabled'] = (bool) $employee->manual_dial_enabled;
            }
            $user = User::whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
            $changed = $employee->branch_id !== $scope['branch_id'] || $employee->team_id !== $scope['team_id']
                || $employee->role !== $scope['role'];
            $callAccessChanged = (bool) $employee->manual_dial_enabled !== $scope['manual_dial_enabled'];
            $oldEndpoint = $employee->endpoint === null ? null : Crypt::decryptString($employee->endpoint);
            $endpointChanged = $oldEndpoint !== ($input['endpoint'] ?? null);
            $reason = $input['reason'] ?? null;
            if (($changed || $endpointChanged || $callAccessChanged) && $reason === null) {
                throw ValidationException::withMessages(['reason' => 'Explain the access or call endpoint change.']);
            }
            if ($changed || $callAccessChanged) {
                if ($changed) {
                    $this->recordMembership($id, $scope);
                }
                $user->session_version++;
                $this->events->append($manager, $employee, $scope, WorkforceEvents::SCOPE_CHANGED, $user->session_version);
                $this->audit->record($manager, $employee,
                    $changed ? 'employee.scope_changed' : 'employee.call_access_changed', $reason);
            }
            if ($endpointChanged) {
                $this->audit->record($manager, $employee, 'employee.endpoint_changed', $reason);
            } else {
                $scope['endpoint'] = $employee->endpoint;
            }
            $user->name = $input['name'];
            $user->save();
            $extension = $employee->extension ?? ($this->access->requiresTeam($scope['role']) ? $this->reserveExtension($id) : null);
            $profile = [];
            if (array_key_exists('restrictions', $input)) {
                $profile['restrictions'] = $input['restrictions'];
            } elseif ($changed) {
                $profile['restrictions'] = null;
            }
            if (array_key_exists('access_points', $input)) {
                $profile['access_points'] = $input['access_points'];
            } elseif ($changed) {
                $profile['access_points'] = null;
            }
            DB::table('employees')->where('id', $id)->update($scope + $profile + [
                'extension' => $extension, 'revision' => $employee->revision + 1,
            ]);
            $organizationId = $employee->organization_id;
            DB::afterCommit(fn () => app(AvailabilityService::class)->invalidateRoutingSnapshot($organizationId));
        }, 3);
    }

    public function deactivate(User $actor, string $id, int $revision, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $revision, $reason): void {
            $manager = $this->lockManager($actor);
            $employee = $this->managed($manager, $id, lock: true);
            $this->retire($manager, $employee, $revision, $reason);
        }, 3);
    }

    public function deactivateSuperAdmin(User $actor, string $id, int $revision, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $revision, $reason): void {
            $manager = $this->access->lockActor($actor);
            abort_unless($manager->role === 'super_admin', 403);
            $employee = DB::table('employees')->where('organization_id', $manager->organization_id)
                ->where('role', 'super_admin')->where('id', $id)->lockForUpdate()->first();
            abort_unless($employee, 404);
            $this->retire($manager, $employee, $revision, $reason);
        }, 3);
    }

    private function retire(stdClass $manager, stdClass $employee, int $revision, string $reason): void
    {
        $this->checkRevision($employee, $revision);
        $user = User::whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
        if ($employee->role === 'super_admin' && $user->email_verified_at !== null && $user->mfa_confirmed_at !== null) {
            $remaining = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
                ->where('employees.organization_id', $employee->organization_id)
                ->where('employees.role', 'super_admin')->where('employees.active', true)
                ->where('employees.id', '!=', $employee->id)->whereNotNull('users.email_verified_at')
                ->whereNotNull('users.mfa_confirmed_at')->lockForUpdate()->first(['employees.id']);
            if (! $remaining) {
                throw new LastActiveSuperAdmin;
            }
        }
        $id = $employee->id;
        DB::table('employees')->where('id', $id)->update(['active' => false, 'revision' => $employee->revision + 1]);
        DB::table('employee_memberships')->where('employee_id', $id)->whereNull('ended_at')
            ->update(['ended_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        DB::table('extension_reservations')->where('employee_id', $id)->whereNull('retired_at')
            ->update(['retired_at' => now('UTC')]);
        DB::table('employee_invitations')->where('employee_id', $id)->whereNull('accepted_at')->delete();
        $user->forceFill(['session_version' => $user->session_version + 1, 'remember_token' => null])->save();
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        $this->events->append($manager, $employee, null, WorkforceEvents::OFFBOARDED, $user->session_version);
        app(AssignmentEngine::class)->release($manager, $employee, $reason);
        app(DispositionService::class)->releaseOnOffboarding($manager, $employee, $reason);
        app(FcmService::class)->revokeForEmployee($id);
        $this->audit->record($manager, $employee,
            $employee->role === 'super_admin' ? 'super_admin.deactivated' : 'employee.deactivated', $reason);
        $organizationId = $employee->organization_id;
        DB::afterCommit(fn () => app(AvailabilityService::class)->invalidateRoutingSnapshot($organizationId));
    }

    /** @return array{token: string, mailed: bool} */
    public function resend(User $actor, string $id): array
    {
        return DB::transaction(function () use ($actor, $id): array {
            $manager = $this->lockManager($actor);
            $employee = $this->managed($manager, $id, lock: true);
            $issued = $this->invitations->issue($employee, User::whereKey($employee->user_id)->firstOrFail());
            $this->audit->record($manager, $employee, 'employee.invitation_resent', 'Replacement onboarding invitation');

            return $issued;
        }, 3);
    }

    public function managed(stdClass $actor, string $id, bool $lock = false): stdClass
    {
        $query = $this->access->directory(DB::table('employees'), $actor)->where('employees.id', $id)
            ->whereIn('role', $this->access->manageableRoles($actor));
        $employee = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($employee, 404);

        return $employee;
    }

    public function createPending(string $organization, string $name, string $email, array $scope): array
    {
        $existingUser = User::where('email', $email)->first();
        if ($existingUser !== null) {
            $existingEmployee = DB::table('employees')->where('user_id', $existingUser->id)->first();
            if ($existingEmployee !== null && $existingEmployee->organization_id === $organization) {
                $message = ! $existingEmployee->active
                    ? 'This email belongs to an offboarded member and cannot be reused.'
                    : ($existingUser->email_verified_at === null
                        ? 'This email already has a pending invitation. Open the member in Employee management and click Resend invitation.'
                        : 'This email already belongs to an active member in this workspace.');

                throw ValidationException::withMessages(['email' => $message]);
            }

            throw ValidationException::withMessages(['email' => 'This email address cannot be invited.']);
        }
        $explicitExtension = $scope['extension'] ?? null;
        unset($scope['extension']);
        $user = User::create(['name' => $name, 'email' => $email, 'password' => Str::random(48)]);
        $id = (string) Str::ulid();
        $employee = ['id' => $id, 'user_id' => $user->id, 'organization_id' => $organization, 'active' => true, 'revision' => 1] + $scope;
        DB::table('employees')->insert($employee);
        if ($this->access->requiresTeam($scope['role'])) {
            $reserved = $explicitExtension !== null
                ? $this->reserveExplicitExtension($id, (string) $explicitExtension)
                : $this->reserveExtension($id);
            DB::table('employees')->where('id', $id)->update(['extension' => $reserved]);
        }
        $this->recordMembership($id, $scope);
        $issued = $this->invitations->issue((object) $employee, $user);

        return ['id' => $id, 'invitation_token' => $issued['token'], 'invitation_mailed' => $issued['mailed']];
    }

    private function lockManager(User $user): stdClass
    {
        $employee = $this->access->lockActor($user);
        abort_unless($this->access->manageableRoles($employee) !== [], 403);

        return $employee;
    }

    private function checkRevision(stdClass $employee, int $revision): void
    {
        abort_unless($employee->active && (int) $employee->revision === $revision, 409);
    }

    private function validateScope(stdClass $actor, array $input): array
    {
        abort_unless(in_array($input['role'], $this->access->manageableRoles($actor), true), 403);
        $branch = $this->access->branches($actor)->where('id', $input['branch_id'])->first();
        if (! $branch) {
            throw ValidationException::withMessages(['branch_id' => 'Choose a branch in your management scope.']);
        }

        $team = $input['team_id'] ?? null;
        $requiresTeam = $this->access->requiresTeam($input['role']);
        if ($requiresTeam && ! DB::table('teams')->where('branch_id', $branch->id)->where('id', $team)->exists()) {
            throw ValidationException::withMessages(['team_id' => 'Choose a team in the selected branch.']);
        }
        if (! $requiresTeam && $team !== null) {
            throw ValidationException::withMessages(['team_id' => 'Branch administrators have branch-wide membership.']);
        }

        return ['role' => $input['role'], 'branch_id' => $branch->id, 'team_id' => $team,
            'endpoint' => isset($input['endpoint']) ? Crypt::encryptString($input['endpoint']) : null,
            'manual_dial_enabled' => (bool) ($input['manual_dial_enabled'] ?? false)];
    }

    private function recordMembership(string $id, array $scope): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('employee_memberships')->where('employee_id', $id)->whereNull('ended_at')->update(['ended_at' => $now]);
        DB::table('employee_memberships')->insert([
            'employee_id' => $id, 'branch_id' => $scope['branch_id'], 'team_id' => $scope['team_id'],
            'role' => $scope['role'], 'started_at' => $now,
        ]);
    }

    private function reserveExplicitExtension(string $employee, string $extension): string
    {
        if (DB::table('employees')->where('extension', $extension)->exists()
            || DB::table('extension_reservations')->where('extension', $extension)->exists()) {
            throw ValidationException::withMessages(['extension' => "Extension {$extension} is already assigned."]);
        }
        DB::table('extension_reservations')->insert([
            'extension' => $extension, 'employee_id' => $employee, 'assigned_at' => now('UTC'),
        ]);
        if (ctype_digit($extension)) {
            $numeric = (int) $extension;
            $next = (int) DB::table('extension_allocator')->where('id', 1)->lockForUpdate()->value('next_extension');
            if ($numeric >= $next) {
                DB::table('extension_allocator')->where('id', 1)->update(['next_extension' => $numeric + 1]);
            }
        }

        return $extension;
    }

    private function reserveExtension(string $employee): string
    {
        $start = config('identity.extension_start');
        $end = config('identity.extension_end');
        abort_unless($start > 0 && $start <= $end && $end <= 9_999_999_999_999_999, 503);
        $next = (int) DB::table('extension_allocator')->where('id', 1)->lockForUpdate()->value('next_extension');
        for ($extension = max($start, $next); $extension <= $end; $extension++) {
            if (DB::table('employees')->where('extension', (string) $extension)->exists()
                || DB::table('extension_reservations')->where('extension', (string) $extension)->exists()) {
                continue;
            }
            DB::table('extension_reservations')->insert([
                'extension' => (string) $extension, 'employee_id' => $employee, 'assigned_at' => now('UTC'),
            ]);
            DB::table('extension_allocator')->where('id', 1)->update(['next_extension' => $extension + 1]);

            return (string) $extension;
        }
        abort(409, 'The configured extension range has no remaining extensions.');
    }
}
