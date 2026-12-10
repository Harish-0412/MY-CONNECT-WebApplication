<?php

namespace App\Http\Controllers;

use App\Identity\WorkforceAccess;
use App\Telephony\TelephonySettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use stdClass;

final class TelephonySettingsController
{
    public function __construct(
        private TelephonySettingsService $settings,
        private WorkforceAccess $access,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->settings->show($this->actor($request)),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->access->authorize($actor, 'governance.manage');

        $input = $request->validate([
            'provider' => ['required', Rule::in(['exotel', 'fake'])],
            'incoming_number' => ['nullable', 'string', 'max:32'],
            'outgoing_number' => ['nullable', 'string', 'max:32'],
            'country' => ['nullable', 'string', 'size:2'],
            'exotel_subdomain' => ['nullable', 'string', 'max:120'],
            'exotel_account_sid' => ['nullable', 'string', 'max:120'],
            'exotel_api_key' => ['nullable', 'string', 'max:255'],
            'exotel_api_token' => ['nullable', 'string', 'max:255'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
            'allow_manual_dial' => ['required', 'boolean'],
            'account_max_concurrency' => ['required', 'integer', 'min:1', 'max:500'],
            'reserved_inbound_headroom' => ['required', 'integer', 'min:0', 'max:250'],
            'branch_max_concurrency' => ['required', 'integer', 'min:1', 'max:250'],
            'employee_per_minute' => ['required', 'integer', 'min:1', 'max:60'],
            'employee_daily_calls' => ['required', 'integer', 'min:1', 'max:5000'],
            'customer_daily_calls' => ['required', 'integer', 'min:1', 'max:50'],
            'organization_daily_calls' => ['required', 'integer', 'min:1', 'max:100000'],
            'enforce_contact_windows' => ['required', 'boolean'],
            'contact_window_start' => ['required', 'integer', 'min:0', 'max:23'],
            'contact_window_end' => ['required', 'integer', 'min:1', 'max:24'],
            'revision' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return response()->json([
            'data' => $this->settings->update($actor, $input),
        ]);
    }

    private function actor(Request $request): stdClass
    {
        return $request->attributes->get('workforce.employee');
    }
}
