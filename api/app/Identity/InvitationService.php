<?php

namespace App\Identity;

use App\Models\User;
use App\Notifications\AccountLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class InvitationService
{
    // The caller holds the employee lock while issuing or replacing an invitation.
    // Returns the raw token and whether the mail left, so an operator can pass the
    // activation link by hand when the mail relay is down.
    /** @return array{token: string, mailed: bool} */
    public function issue(stdClass $employee, User $user): array
    {
        abort_unless($employee->active && $user->email_verified_at === null, 409);
        $token = bin2hex(random_bytes(32));
        DB::table('employee_invitations')->upsert([[
            'employee_id' => $employee->id,
            'token_digest' => hash('sha256', $token),
            'expires_at' => now('UTC')->addMinutes(config('identity.invitation_minutes')),
            'accepted_at' => null,
        ]], ['employee_id']);
        $organization = DB::table('organizations')->where('id', $employee->organization_id)->value('name');
        $branch = $employee->branch_id
            ? DB::table('branches')->where('id', $employee->branch_id)->value('name') : null;
        $team = $employee->team_id
            ? DB::table('teams')->where('id', $employee->team_id)->value('name') : null;
        $mailed = true;
        try {
            $user->notify(new AccountLink($token, invitation: true, assignment: [
                'employee_id' => $employee->id,
                'role' => $employee->role,
                'organization' => $organization,
                'branch' => $branch,
                'team' => $team,
            ], frontendUrl: $this->resolveFrontendUrl()));
        } catch (\Throwable $error) {
            $mailed = false;
            report($error);
        }

        return ['token' => $token, 'mailed' => $mailed];
    }

    private function resolveFrontendUrl(): ?string
    {
        $configured = config('identity.frontend_url');
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }
        if (! app()->bound('request')) {
            return null;
        }
        $request = request();
        if (! $request->user()) {
            return null;
        }
        $candidate = $request->headers->get('Origin') ?: $request->headers->get('Referer');
        if (! is_string($candidate) || $candidate === '') {
            return null;
        }
        $parts = parse_url($candidate);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $isVercel = str_ends_with($host, '.vercel.app');
        $isLocal = in_array($host, ['localhost', '127.0.0.1'], true);
        if (! $isVercel && ! $isLocal && $host !== $appHost) {
            return null;
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$host.$port;
    }

    // Set IDENTITY_EXPOSE_INVITATION_LINKS to return the link to the inviting administrator.
    // A failed mail always returns the link, so the invite is never lost.
    public static function expose(string $token, bool $mailed = true): ?string
    {
        return config('identity.expose_invitation_links') || ! $mailed ? $token : null;
    }

    public function accept(string $token, string $password): void
    {
        $this->acceptWith($token, function (User $user, bool $accepted) use ($password): void {
            if ($accepted || $user->firebase_uid !== null) {
                throw $this->invalidInvitation();
            }
            $user->forceFill(['password' => $password, 'email_verified_at' => now('UTC')])->save();
        });
    }

    public function acceptFirebase(string $token, FirebaseIdentity $identity): User
    {
        return $this->acceptWith($token, function (User $user, bool $accepted) use ($identity): void {
            if ($accepted && $user->firebase_uid === $identity->uid) {
                return;
            }
            if ($accepted || $user->firebase_uid !== null || $user->email_verified_at !== null
                || strtolower($user->email) !== $identity->email || User::where('firebase_uid', $identity->uid)->exists()) {
                throw $this->invalidInvitation();
            }
            $user->forceFill(['password' => Str::random(48), 'firebase_uid' => $identity->uid,
                'email_verified_at' => now('UTC')])->save();
        });
    }

    private function acceptWith(string $token, \Closure $activate): User
    {
        $digest = hash('sha256', $token);

        return DB::transaction(function () use ($digest, $activate): User {
            $id = DB::table('employee_invitations')->where('token_digest', $digest)->value('employee_id');
            $employee = $id ? DB::table('employees')->where('id', $id)->lockForUpdate()->first() : null;
            $invitation = $employee?->active ? DB::table('employee_invitations')
                ->where('employee_id', $id)->where('token_digest', $digest)->lockForUpdate()->first() : null;
            if ($invitation === null || ($invitation->accepted_at === null && Carbon::parse($invitation->expires_at, 'UTC')->isPast())) {
                throw $this->invalidInvitation();
            }
            $user = User::whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
            $activate($user, $invitation->accepted_at !== null);
            if ($invitation->accepted_at === null) {
                DB::table('employee_invitations')->where('employee_id', $id)->update(['accepted_at' => now('UTC')]);
            }

            return $user;
        }, 3);
    }

    private function invalidInvitation(): ValidationException
    {
        return ValidationException::withMessages(['token' => 'This invitation is invalid, expired, already used, or belongs to another email address.']);
    }
}
