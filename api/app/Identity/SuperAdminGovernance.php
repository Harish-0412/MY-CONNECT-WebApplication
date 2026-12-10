<?php

namespace App\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use stdClass;

final class SuperAdminGovernance
{
    public function __construct(
        private WorkforceAccess $access,
        private EmployeeLifecycle $employees,
        private InvitationService $invitations,
        private PrivilegedAudit $audit,
    ) {}

    public function invite(User $actor, string $name, string $email, string $reason): array
    {
        return DB::transaction(function () use ($actor, $name, $email, $reason): array {
            $manager = $this->lockSuperAdmin($actor);
            $scope = ['role' => 'super_admin', 'branch_id' => null, 'team_id' => null];
            $created = $this->employees->createPending($manager->organization_id, $name, $email, $scope);
            $target = (object) (['id' => $created['id'], 'organization_id' => $manager->organization_id] + $scope);
            $this->audit->record($manager, $target, 'super_admin.invited', $reason);

            return $created;
        }, 3);
    }

    /** @return array{token: string, mailed: bool} */
    public function resend(User $actor, string $id, string $reason): array
    {
        return DB::transaction(function () use ($actor, $id, $reason): array {
            $manager = $this->lockSuperAdmin($actor);
            $target = DB::table('employees')->where('organization_id', $manager->organization_id)
                ->where('role', 'super_admin')->where('id', $id)->lockForUpdate()->first();
            abort_unless($target, 404);
            $issued = $this->invitations->issue($target, User::whereKey($target->user_id)->firstOrFail());
            $this->audit->record($manager, $target, 'super_admin.invitation_resent', $reason);

            return $issued;
        }, 3);
    }

    private function lockSuperAdmin(User $actor): stdClass
    {
        $manager = $this->access->lockActor($actor);
        abort_unless($manager->role === 'super_admin', 403);

        return $manager;
    }
}
