<?php

namespace App\Http\Middleware;

use App\Identity\BrowserIdentity;
use App\Identity\WorkforceAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireIdentitySession
{
    public function __construct(private BrowserIdentity $identity, private WorkforceAccess $access) {}

    public function handle(Request $request, Closure $next, string $mode = 'full'): Response
    {
        $user = $request->user();
        abort_unless($request->hasSession() && $user, 401);
        if ($request->session()->get('identity.version') !== $user->session_version
            || ($user->firebase_uid !== null && $request->session()->get('identity.firebase_expires_at', 0) <= now()->timestamp)
            || $this->identity->revoked($request->session()->getId())) {
            $this->identity->signOut($request);
            abort(401);
        }

        $employee = $this->access->current($user);
        $demo = $this->identity->demo($request);
        abort_if($demo && $mode === 'workforce', 403);
        abort_unless($demo || $user->email_verified_at !== null, 403);
        $request->attributes->set('workforce.employee', $employee);

        return $next($request);
    }
}
