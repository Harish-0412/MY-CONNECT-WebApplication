<?php

use App\Identity\EmployeeLifecycle;
use App\Identity\InvitationService;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

Artisan::command('workforce:bootstrap {organization} {timezone} {name} {email}', function (EmployeeLifecycle $employees): int {
    $input = Validator::make([
        'organization' => $this->argument('organization'), 'timezone' => $this->argument('timezone'),
        'name' => $this->argument('name'), 'email' => Str::lower($this->argument('email')),
    ], ['organization' => ['required', 'string', 'max:150'], 'timezone' => ['required', 'timezone'],
        'name' => ['required', 'string', 'max:150'], 'email' => ['required', 'email', 'max:254']])->validate();
    $organization = (string) Str::ulid();
    DB::transaction(function () use ($employees, $input, $organization): void {
        DB::table('organizations')->insert(['id' => $organization, 'name' => $input['organization'], 'timezone' => $input['timezone']]);
        $employees->createPending($organization, $input['name'], $input['email'], [
            'role' => 'super_admin', 'branch_id' => null, 'team_id' => null,
        ]);
    }, 3);
            $this->line($organization);
        $this->comment('The invitation link is in the local mail log or returned by the workforce API.');

    return 0;
})->purpose('Create an organization and queue an invitation for its first administrator');

Artisan::command('workforce:cancel-bootstrap {organization_id} {reason}', function (): int {
    $input = Validator::make($this->arguments(), ['organization_id' => ['required', 'string', 'max:48'],
        'reason' => ['required', 'string', 'max:500']])->validate();
    $removed = DB::transaction(function () use ($input): bool {
        $id = $input['organization_id'];
        $organization = DB::table('organizations')->where('id', $id)->lockForUpdate()->first();
        if (! $organization || DB::table('branches')->where('organization_id', $id)->exists()
            || DB::table('privileged_audit')->where('organization_id', $id)->exists()) {
            return false;
        }
        $staff = DB::table('employees')->where('organization_id', $id)->lockForUpdate()->get();
        $initial = $staff->first();
        if ($staff->count() !== 1 || $initial->role !== 'super_admin' || ! $initial->active || $initial->revision != 1) {
            return false;
        }
        $invitation = DB::table('employee_invitations')->where('employee_id', $initial->id)->lockForUpdate()->first();
        $user = User::whereKey($initial->user_id)->lockForUpdate()->firstOrFail();
        if (! $invitation || $invitation->accepted_at !== null || $user->email_verified_at !== null) {
            return false;
        }
        DB::table('privileged_audit')->insert(['entry_key' => (string) Str::ulid(), 'organization_id' => $id,
            'structure_type' => 'organization', 'structure_id' => $id, 'action' => 'organization.bootstrap_cancelled',
            'reason' => $input['reason'], 'occurred_at' => now('UTC')]);
        DB::table('employee_invitations')->where('employee_id', $initial->id)->delete();
        DB::table('employee_memberships')->where('employee_id', $initial->id)->delete();
        DB::table('employees')->where('id', $initial->id)->delete();
        $user->delete();
        DB::table('organizations')->where('id', $id)->delete();

        return true;
    }, 3);
    if (! $removed) {
        $this->error('Choose an unused organization with only its original, unaccepted administrator invitation.');

        return 1;
    }
    $this->info('Organization bootstrap cancelled.');

    return 0;
})->purpose('Remove an unused organization and cancel its initial invitation');

Artisan::command('workforce:add-team {organization_id} {branch} {team}', function (): int {
    $input = Validator::make($this->arguments(), [
        'organization_id' => ['required', 'string', 'max:48'], 'branch' => ['required', 'string', 'max:150'],
        'team' => ['required', 'string', 'max:150'],
    ])->validate();
    $ids = DB::transaction(function () use ($input): array {
        $organization = DB::table('organizations')->where('id', $input['organization_id'])->lockForUpdate()->first();
        if (! $organization) {
            throw new InvalidArgumentException('Organization ID does not exist.');
        }
        $branch = DB::table('branches')->where('organization_id', $organization->id)->where('name', $input['branch'])->value('id');
        if ($branch === null) {
            $branch = (string) Str::ulid();
            DB::table('branches')->insert(['id' => $branch, 'organization_id' => $organization->id, 'name' => $input['branch']]);
        }
        $team = DB::table('teams')->where('branch_id', $branch)->where('name', $input['team'])->value('id');
        if ($team === null) {
            $team = (string) Str::ulid();
            DB::table('teams')->insert(['id' => $team, 'branch_id' => $branch, 'name' => $input['team']]);
        }

        return ['branch_id' => $branch, 'team_id' => $team];
    }, 3);
    $this->line(json_encode($ids, JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Provision a branch and team for an existing organization');

Artisan::command('workforce:resend {email}', function (InvitationService $invitations): int {
    DB::transaction(function () use ($invitations): void {
        $user = User::where('email', Str::lower($this->argument('email')))->firstOrFail();
        $employee = DB::table('employees')->where('user_id', $user->id)->lockForUpdate()->first();
        if ($employee === null) {
            throw new InvalidArgumentException('Employee account does not exist.');
        }
        $invitations->issue($employee, $user);
    }, 3);
    $this->info('Invitation queued.');

    return 0;
})->purpose('Replace an unaccepted invitation and email a new link');
