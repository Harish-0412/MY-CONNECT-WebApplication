<?php

namespace App\Identity;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WorkspaceRegistration
{
    public function __construct(private PrivilegedAudit $audit) {}

    public function register(string $organization, string $timezone, string $branch, string $name, FirebaseIdentity $identity): User
    {
        try {
            return DB::transaction(function () use ($organization, $timezone, $branch, $name, $identity): User {
                $existing = User::where('firebase_uid', $identity->uid)->first();
                if ($existing !== null) {
                    return $existing;
                }
                if (User::where('email', $identity->email)->exists()) {
                    throw ValidationException::withMessages(['email' => 'This email already belongs to a workspace. Use your invitation or existing sign-in.']);
                }

                return $this->create($organization, $timezone, $branch, $name, $identity);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $existing = User::where('firebase_uid', $identity->uid)->first();
            if ($existing !== null) {
                return $existing;
            }
            throw ValidationException::withMessages(['email' => 'This email already belongs to a workspace. Use your invitation or existing sign-in.']);
        }
    }

    private function create(string $organization, string $timezone, string $branch, string $name, FirebaseIdentity $identity): User
    {
        $organizationId = (string) Str::ulid();
        DB::table('organizations')->insert([
            'id' => $organizationId, 'name' => $organization, 'timezone' => $timezone, 'revision' => 1,
        ]);
        $branchId = (string) Str::ulid();
        DB::table('branches')->insert(['id' => $branchId, 'organization_id' => $organizationId, 'name' => $branch, 'revision' => 1]);
        $user = User::create(['name' => $name, 'email' => $identity->email, 'password' => Str::random(48)]);
        $user->forceFill(['firebase_uid' => $identity->uid, 'email_verified_at' => now('UTC'),
            'mfa_confirmed_at' => $identity->totpVerified ? now('UTC') : null])->save();
        $user->refresh();
        $id = (string) Str::ulid();
        DB::table('employees')->insert([
            'id' => $id, 'user_id' => $user->id, 'organization_id' => $organizationId,
            'branch_id' => null, 'team_id' => null, 'role' => 'super_admin', 'active' => true, 'revision' => 1,
        ]);
        DB::table('employee_memberships')->insert([
            'employee_id' => $id, 'branch_id' => null, 'team_id' => null, 'role' => 'super_admin',
            'started_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $owner = (object) ['id' => $id, 'organization_id' => $organizationId,
            'branch_id' => null, 'team_id' => null, 'role' => 'super_admin'];
        $this->audit->record($owner, $owner, 'organization.registered', 'Workspace owner registration');
        $this->audit->structure($owner, 'branches', $branchId, $branchId, 'created', 'Initial workspace setup');

        return $user;
    }
}
