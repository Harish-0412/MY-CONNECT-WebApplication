<?php

namespace App\Http\Controllers;

use App\Telephony\AvailabilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use stdClass;

final class AvailabilityController
{
    public function __construct(private AvailabilityService $availability) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'branch_id' => ['nullable', 'string', 'max:48'],
            'status' => ['nullable', Rule::in(AvailabilityService::ALL_STATUSES)],
        ]);

        return response()->json([
            'data' => $this->availability->overview(
                $this->actor($request),
                $input['branch_id'] ?? null,
                $input['status'] ?? null,
            ),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', 'required_without:heartbeat_only', Rule::in(AvailabilityService::MANUAL_STATUSES)],
            'heartbeat_only' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'data' => $this->availability->update($this->actor($request), $input),
        ]);
    }

    private function actor(Request $request): stdClass
    {
        return $request->attributes->get('workforce.employee');
    }
}
