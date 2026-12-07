<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DemoSessionController
{
    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('phase0.demo_sessions');
    }

    public function capabilities(): JsonResponse
    {
        return response()->json(['data' => ['demo_sessions' => self::enabled()]])
            ->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): Response
    {
        abort_unless(self::enabled(), 404);
        abort_unless($request->hasSession(), 419);
        $input = $request->validate(['employee_id' => ['required', 'string', 'max:48']]);
        $employee = DB::table('employees')->where('id', $input['employee_id'])->first();
        abort_unless($employee?->active, 403);

        Auth::guard('web')->login(User::findOrFail($employee->user_id));
        $request->session()->regenerate();

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request): Response
    {
        abort_unless($request->hasSession(), 419);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
