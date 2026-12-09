<?php

namespace App\Http\Controllers;

use App\Identity\BrowserIdentity;
use App\Identity\FirebaseIdentity;
use App\Identity\InvitationService;
use App\Identity\WorkforceAccess;
use App\Identity\WorkspaceRegistration;
use App\Models\User;
use App\Rules\BusinessTimezone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RegistrationController
{
    public function __construct(private BrowserIdentity $browser, private WorkforceAccess $access) {}

    public function session(Request $request): JsonResponse
    {
        $identity = $this->firebase($request);
        $user = User::where('firebase_uid', $identity->uid)->first();
        if ($user === null) {
            $existing = User::where('email', $identity->email)->first();
            if ($existing === null && config('identity.require_mfa') && ! $identity->totpVerified) {
                return $this->state($identity->totpEnrolled ? 'firebase_mfa_required' : 'firebase_mfa_enrollment');
            }

            return $this->state(match (true) {
                $existing === null => 'onboarding',
                $existing->email_verified_at === null => 'invitation_required',
                default => 'existing_account',
            });
        }

        return $this->open($request, $user, $identity);
    }

    public function accept(Request $request, InvitationService $invitations): JsonResponse
    {
        $input = $request->validate(['token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);
        $identity = $this->firebase($request);
        $user = $invitations->acceptFirebase($input['token'], $identity);

        return $this->open($request, $user, $identity);
    }

    public function store(Request $request, WorkspaceRegistration $registration): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'organization' => ['required', 'string', 'max:150'],
            'timezone' => ['required', new BusinessTimezone],
            'branch' => ['required', 'string', 'max:150'],
        ]);
        $identity = $this->firebase($request);
        if (config('identity.require_mfa') && ! $identity->totpVerified) {
            return $this->state($identity->totpEnrolled ? 'firebase_mfa_required' : 'firebase_mfa_enrollment');
        }
        $user = $registration->register($input['organization'], $input['timezone'], $input['branch'], $input['name'], $identity);

        return $this->open($request, $user, $identity, 201);
    }

    private function firebase(Request $request): FirebaseIdentity
    {
        abort_unless($request->hasSession(), 419);
        $input = $request->validate(['id_token' => ['required', 'string', 'max:16000']]);

        return FirebaseIdentity::fromToken($input['id_token']);
    }

    private function open(Request $request, User $user, FirebaseIdentity $identity, int $status = 200): JsonResponse
    {
        abort_unless($user->firebase_uid === $identity->uid && $user->email_verified_at !== null, 403);
        $employee = $this->access->current($user);
        if ($this->access->requiresMfa($employee) && ! $identity->totpVerified) {
            return $this->state($identity->totpEnrolled ? 'firebase_mfa_required' : 'firebase_mfa_enrollment');
        }
        if ($identity->totpVerified && $user->mfa_confirmed_at === null) {
            User::whereKey($user->id)->whereNull('mfa_confirmed_at')->update(['mfa_confirmed_at' => now('UTC')]);
        }
        $session = $request->session();
        if ($request->user()?->id !== $user->id || $session->get('identity.version') !== $user->session_version
            || $session->get('identity.firebase_expires_at', 0) <= now()->timestamp
            || $this->browser->revoked($session->getId())) {
            $this->browser->signIn($request, $user, mfa: $identity->totpVerified);
        } else {
            $this->browser->recordProof($request, $user, $identity->totpVerified);
        }
        $session->put('identity.firebase_expires_at', $identity->expiresAt);

        return $this->state('authenticated', $status);
    }

    private function state(string $state, int $status = 200): JsonResponse
    {
        return response()->json(['data' => ['state' => $state]], $status)->header('Cache-Control', 'no-store');
    }
}
