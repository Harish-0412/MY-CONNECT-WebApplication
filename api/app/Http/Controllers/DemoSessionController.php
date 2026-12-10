<?php

namespace App\Http\Controllers;

use App\Identity\BrowserIdentity;
use App\Models\User;
use App\Telephony\TelephonyManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class DemoSessionController
{
    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('phase0.demo_sessions');
    }

    public function capabilities(TelephonyManager $telephony): JsonResponse
    {
        return response()->json(['data' => [
            'demo_sessions' => self::enabled(),
            'workforce_stream' => (bool) config('phase0.workforce_stream'),
            'telephony_provider' => $telephony->active()->providerKey(),
            'telephony_simulation' => $telephony->simulationAllowed(),
        ]])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, BrowserIdentity $identity): Response
    {
        abort_unless(self::enabled(), 404);
        abort_unless($request->hasSession(), 419);
        $input = $request->validate(['employee_id' => ['required', 'string', 'max:48']]);
        $employee = DB::table('employees')->where('id', $input['employee_id'])->first();
        abort_unless($employee?->active, 403);

        $identity->signIn($request, User::findOrFail($employee->user_id));
        $request->session()->put('identity.demo', true);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
