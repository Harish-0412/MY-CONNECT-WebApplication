<?php

namespace App\Identity;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class BrowserIdentity
{
    public function signIn(Request $request, User $user, bool $mfa = false): void
    {
        Auth::guard('web')->login($user);
        $request->session()->forget(['identity.challenge', 'identity.demo', 'identity.enrollment_until']);
        $request->session()->regenerate();
        $this->recordProof($request, $user, $mfa);
    }

    public function recordProof(Request $request, User $user, bool $mfa): void
    {
        $request->session()->put([
            'identity.version' => $user->session_version,
            'identity.mfa' => $mfa,
        ]);
    }

    public function signOut(Request $request): void
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    public function demo(Request $request): bool
    {
        return app()->environment(['local', 'testing']) && config('phase0.demo_sessions')
            && $request->session()->get('identity.demo') === true;
    }
}
