<?php

namespace App\Telephony;

use Illuminate\Http\Request;

interface TelephonyProvider
{
    public function providerKey(): string;

    public function accountKey(): string;

    public function defaultCallerId(): ?string;

    /**
     * @param  array{from: string, to: string, caller_id: string, request_id: string, status_callback_url?: ?string, record?: bool, custom_field?: ?string}  $request
     */
    public function initiateCall(array $request): ProviderDispatchResult;

    public function fetchCallDetails(string $providerCallId, ?string $requestId = null): ?NormalizedProviderEvent;

    public function verifyWebhook(Request $request): bool;

    public function normalizeWebhook(Request $request): NormalizedProviderEvent;
}
