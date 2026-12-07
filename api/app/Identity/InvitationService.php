<?php

namespace App\Identity;

use App\Models\User;
use App\Notifications\AccountLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

final class InvitationService
{
    // The caller holds the employee lock while issuing or replacing an invitation.
    public function issue(stdClass $employee, User $user): void
    {
        abort_unless($employee->active && $user->email_verified_at === null, 409);
        $token = bin2hex(random_bytes(32));
        DB::table('employee_invitations')->upsert([[
            'employee_id' => $employee->id,
            'token_digest' => hash('sha256', $token),
            'expires_at' => now('UTC')->addMinutes(config('identity.invitation_minutes')),
            'accepted_at' => null,
        ]], ['employee_id']);
        $user->notify(new AccountLink($token, invitation: true));
    }

    public function accept(string $token, string $password): void
    {
        $digest = hash('sha256', $token);
        DB::transaction(function () use ($digest, $password): void {
            $id = DB::table('employee_invitations')->where('token_digest', $digest)->value('employee_id');
            $employee = $id ? DB::table('employees')->where('id', $id)->lockForUpdate()->first() : null;
            $invitation = $employee?->active ? DB::table('employee_invitations')
                ->where('employee_id', $id)->where('token_digest', $digest)->whereNull('accepted_at')
                ->where('expires_at', '>', now('UTC'))->lockForUpdate()->first() : null;
            if ($invitation === null) {
                throw ValidationException::withMessages(['token' => 'This invitation is invalid, expired, or already used.']);
            }
            $user = User::whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
            $user->forceFill(['password' => $password, 'email_verified_at' => now('UTC')])->save();
            DB::table('employee_invitations')->where('employee_id', $id)->update(['accepted_at' => now('UTC')]);
        }, 3);
    }
}
