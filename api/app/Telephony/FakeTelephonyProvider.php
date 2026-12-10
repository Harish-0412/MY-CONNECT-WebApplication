<?php

namespace App\Telephony;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class FakeTelephonyProvider implements TelephonyProvider
{
    public function providerKey(): string
    {
        return 'fake';
    }

    public function accountKey(): string
    {
        return 'fake-sandbox';
    }

    public function defaultCallerId(): ?string
    {
        return '+918040000001';
    }

    public function initiateCall(array $request): ProviderDispatchResult
    {
        $to = $request['to'];
        if (str_ends_with($to, '0000')) {
            return new ProviderDispatchResult(
                status: 'rejected',
                providerStatus: 'rejected',
                publicIdentity: $request['caller_id'],
                errorMessage: 'Destination rejected by simulated provider.',
            );
        }

        if (str_ends_with($to, '9999')) {
            return new ProviderDispatchResult(
                status: 'uncertain',
                providerCallId: 'fake-uncertain-'.Str::ulid(),
                providerStatus: 'timeout',
                publicIdentity: $request['caller_id'],
                errorMessage: 'Provider dispatch timed out before confirmation.',
            );
        }

        return new ProviderDispatchResult(
            status: 'accepted',
            providerCallId: 'fake-'.Str::ulid(),
            providerStatus: 'queued',
            publicIdentity: $request['caller_id'],
        );
    }

    public function fetchCallDetails(string $providerCallId, ?string $requestId = null): ?NormalizedProviderEvent
    {
        if (str_starts_with($providerCallId, 'fake-missing-')) {
            return null;
        }

        $now = CarbonImmutable::now('UTC');

        return new NormalizedProviderEvent(
            provider: $this->providerKey(),
            accountKey: $this->accountKey(),
            eventKey: 'reconcile:'.$providerCallId.':terminal',
            providerCallId: $providerCallId,
            requestId: $requestId,
            eventType: 'terminal',
            normalizedState: 'terminal',
            terminalOutcome: str_starts_with($providerCallId, 'fake-uncertain-') ? 'failed' : 'completed',
            providerStatus: str_starts_with($providerCallId, 'fake-uncertain-') ? 'failed' : 'completed',
            occurredAt: $now,
            durationSeconds: str_starts_with($providerCallId, 'fake-uncertain-') ? 0 : 42,
            customerDurationSeconds: str_starts_with($providerCallId, 'fake-uncertain-') ? 0 : 38,
            rawPayload: [
                'call_id' => $providerCallId,
                'request_id' => $requestId,
                'type' => 'terminal',
                'reconciled' => true,
            ],
        );
    }

    public function verifyWebhook(Request $request): bool
    {
        $secret = config('telephony.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            return ! app()->isProduction();
        }

        $provided = $request->header('X-Telephony-Webhook-Token') ?? $request->query('token');

        return is_string($provided) && hash_equals($secret, $provided);
    }

    public function normalizeWebhook(Request $request): NormalizedProviderEvent
    {
        $payload = $request->all();
        $type = strtolower((string) ($payload['type'] ?? 'initiated'));
        $outcome = isset($payload['terminal_outcome']) ? strtolower((string) $payload['terminal_outcome']) : null;

        [$state, $defaultOutcome] = match ($type) {
            'ringing' => ['ringing', null],
            'answered', 'connected', 'transferred' => ['connected', null],
            'missed' => ['terminal', 'missed'],
            'terminal' => ['terminal', $outcome ?? 'completed'],
            'recording_ready' => ['terminal', $outcome],
            default => ['requested', null],
        };

        $occurredAt = isset($payload['occurred_at'])
            ? CarbonImmutable::parse((string) $payload['occurred_at'], 'UTC')
            : CarbonImmutable::now('UTC');

        $callId = isset($payload['call_id']) ? (string) $payload['call_id'] : null;
        $requestId = isset($payload['request_id']) ? (string) $payload['request_id'] : null;
        $duration = isset($payload['duration_seconds']) ? max(0, (int) $payload['duration_seconds']) : null;
        $customerDuration = isset($payload['customer_duration_seconds'])
            ? max(0, (int) $payload['customer_duration_seconds'])
            : $duration;

        $eventKey = isset($payload['event_id']) && is_string($payload['event_id']) && $payload['event_id'] !== ''
            ? $payload['event_id']
            : hash('sha256', implode('|', [
                $this->providerKey(),
                $callId ?? '',
                $requestId ?? '',
                $type,
                $defaultOutcome ?? '',
                $occurredAt->toIso8601String(),
                (string) ($duration ?? ''),
            ]));

        return new NormalizedProviderEvent(
            provider: $this->providerKey(),
            accountKey: $this->accountKey(),
            eventKey: $eventKey,
            providerCallId: $callId,
            requestId: $requestId,
            eventType: $type,
            normalizedState: $state,
            terminalOutcome: $defaultOutcome,
            providerStatus: (string) ($payload['provider_status'] ?? $type),
            occurredAt: $occurredAt,
            durationSeconds: $duration,
            customerDurationSeconds: $customerDuration,
            recordingRef: isset($payload['recording_url']) ? (string) $payload['recording_url'] : null,
            legs: is_array($payload['legs'] ?? null) ? array_values($payload['legs']) : [],
            rawPayload: $payload,
        );
    }
}
