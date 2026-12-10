<?php

namespace App\Http\Controllers;

use App\Telephony\CallLifecycleService;
use App\Telephony\TelephonyManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class TelephonyWebhookController
{
    public function __construct(
        private TelephonyManager $telephony,
        private CallLifecycleService $lifecycle,
    ) {}

    public function __invoke(Request $request, string $provider): JsonResponse
    {
        try {
            $adapter = $this->telephony->driver($provider);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        if (! $adapter->verifyWebhook($request)) {
            abort(403, 'Webhook authentication failed.');
        }

        $result = $this->lifecycle->ingestWebhook($adapter, $request);

        return response()->json(['data' => $result], $result['status'] === 'duplicate' ? 200 : 202);
    }
}
