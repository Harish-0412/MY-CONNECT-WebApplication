<?php

namespace App\Http\Controllers;

use App\Identity\Authenticator;
use App\Identity\BrowserIdentity;
use App\Identity\InvitationService;
use App\Identity\PrivilegedAudit;
use App\Identity\WorkforceAccess;
use App\Models\User;
use App\Notifications\AccountLink;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

final class IdentityController
{
    public function __construct(private BrowserIdentity $identity, private WorkforceAccess $access) {}

    public function login(Request $request): JsonResponse
    {
        $this->requireBrowser($request);
        $input = $request->validate(['email' => ['required', 'email', 'max:254'], 'password' => ['required', 'string', 'max:255']]);
        $guard = Auth::guard('web');
        $valid = $guard->validate(['email' => Str::lower($input['email']), 'password' => $input['password']]);
        $user = $valid ? $guard->getLastAttempted() : null;
        $employee = $user?->email_verified_at !== null && $user->firebase_uid === null ? $this->access->employee($user) : null;
        if (! $employee?->active || ! $this->access->validScope($employee)) {
            throw ValidationException::withMessages(['email' => 'These credentials could not be verified.']);
        }
        $this->identity->signOut($request);

        if ($this->access->requiresMfa($employee) && $user->mfa_confirmed_at !== null) {
            $request->session()->put('identity.challenge', [
                'user' => $user->id, 'version' => $user->session_version,
                'expires' => now()->addMinutes(config('identity.challenge_minutes'))->timestamp,
            ]);

            return $this->state('mfa_challenge');
        }
        $this->identity->signIn($request, $user);

        if ($this->access->requiresMfa($employee)) {
            $request->session()->put('identity.enrollment_until', now()->addMinutes(config('identity.challenge_minutes'))->timestamp);

            return $this->state('mfa_enrollment');
        }

        return $this->state('authenticated');
    }

    public function challenge(Request $request, Authenticator $authenticator): JsonResponse
    {
        $this->requireBrowser($request);
        $input = $request->validate(['code' => ['required', 'string', 'max:32'], 'recovery' => ['required', 'boolean']]);
        $pending = $request->session()->get('identity.challenge');
        if (! $pending || $pending['expires'] <= now()->timestamp) {
            $request->session()->forget('identity.challenge');
            abort(401);
        }
        $user = $authenticator->completeChallenge($pending['user'], $pending['version'], $input['code'], $input['recovery']);
        $this->identity->signIn($request, $user, mfa: true);

        return $this->state('authenticated');
    }

    public function beginEnrollment(Request $request, Authenticator $authenticator): JsonResponse
    {
        abort_unless($request->attributes->get('identity.mfa_enrollment_required'), 403);

        return response()->json(['data' => $authenticator->setup($request->user())])->header('Cache-Control', 'no-store');
    }

    public function confirmEnrollment(Request $request, Authenticator $authenticator): JsonResponse
    {
        abort_unless($request->attributes->get('identity.mfa_enrollment_required'), 403);
        $input = $request->validate(['code' => ['required', 'string', 'digits:6']]);
        [$user, $codes] = $authenticator->confirm($request->user(), $input['code']);
        $this->identity->signIn($request, $user, mfa: true);

        return response()->json(['data' => ['recovery_codes' => $codes]])->header('Cache-Control', 'no-store');
    }

    public function activate(Request $request, InvitationService $invitations): Response
    {
        $this->requireBrowser($request);
        abort_unless(config('identity.allow_legacy_activation'), 404);
        $input = $request->validate(['token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'password' => $this->passwordRules()]);
        $invitations->accept($input['token'], $input['password']);
        $this->identity->signOut($request);

        return response()->noContent();
    }

    public function requestReset(Request $request): Response
    {
        $this->requireBrowser($request);
        $input = $request->validate(['email' => ['required', 'email', 'max:254']]);
        $email = Str::lower($input['email']);
        DB::transaction(function () use ($email): void {
            $user = User::where('email', $email)->lockForUpdate()->first();
            if ($user?->email_verified_at !== null && $user->firebase_uid === null && $this->access->employee($user)?->active) {
                Password::sendResetLink(['email' => $email], function (User $user, string $token): void {
                    $user->notify(new AccountLink($token, invitation: false));
                });
            }
        }, 3);

        return response()->noContent(202);
    }

    public function reset(Request $request, PrivilegedAudit $audit): Response
    {
        $this->requireBrowser($request);
        $input = $request->validate([
            'email' => ['required', 'email', 'max:254'], 'token' => ['required', 'string', 'max:255'],
            'password' => $this->passwordRules(), 'password_confirmation' => ['required', 'string'],
        ]);
        $input['email'] = Str::lower($input['email']);
        DB::transaction(function () use ($input, $audit): void {
            $user = User::where('email', $input['email'])->lockForUpdate()->first();
            $employee = $user ? $this->access->employee($user) : null;
            if ($user?->email_verified_at === null || $user->firebase_uid !== null || ! $employee?->active
                || Password::reset($input, function (User $user, string $password) use ($employee, $audit): void {
                    $user->forceFill([
                        'password' => $password, 'remember_token' => Str::random(60),
                        'session_version' => $user->session_version + 1,
                    ])->save();
                    if ($this->access->requiresMfa($employee)) {
                        $audit->record($employee, $employee, 'administrator.password_reset', 'Password reset link accepted');
                    }
                    DB::afterCommit(fn () => event(new PasswordReset($user)));
                }) !== Password::PASSWORD_RESET) {
                throw ValidationException::withMessages(['token' => 'This reset link is invalid, expired, or already used.']);
            }
        }, 3);
        $this->identity->signOut($request);

        return response()->noContent();
    }

    public function logout(Request $request): Response
    {
        $this->requireBrowser($request);
        $this->identity->signOut($request);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    private function state(string $state): JsonResponse
    {
        return response()->json(['data' => ['state' => $state]])->header('Cache-Control', 'no-store');
    }

    private function requireBrowser(Request $request): void
    {
        abort_unless($request->hasSession(), 419);
    }

    private function passwordRules(): array
    {
        return ['required', 'string', 'confirmed', PasswordRule::min(config('identity.minimum_password_length')),
            function (string $attribute, string $value, \Closure $fail): void {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Use a password of at most 72 bytes with no null character.');
                }
            }];
    }
}
