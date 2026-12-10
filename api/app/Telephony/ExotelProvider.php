<?php

namespace App\Telephony;

use App\Support\TlsBundle;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class ExotelProvider implements TelephonyProvider
{
    public function providerKey(): string
    {
        return 'exotel';
    }

    public function accountKey(): string
    {
        return (string) ($this->settings()['account_sid'] ?? 'unconfigured');
    }

    public function defaultCallerId(): ?string
    {
        $numbers = $this->settings()['numbers'] ?? [];

        return $numbers[0] ?? null;
    }

    public function ownsPublicNumber(string $normalizedNumber): bool
    {
        $targetDigits = $this->lastTenDigits($normalizedNumber);
        if ($targetDigits === '') {
            return false;
        }
        foreach ($this->settings()['numbers'] ?? [] as $number) {
            if ($this->lastTenDigits((string) $number) === $targetDigits) {
                return true;
            }
        }

        return false;
    }

    public function initiateCall(array $request): ProviderDispatchResult
    {
        $override = is_array($request['exotel_settings'] ?? null) ? $request['exotel_settings'] : [];
        $settings = $this->mergeSettings($override);
        if (! $this->isConfigured($settings)) {
            return new ProviderDispatchResult(
                status: 'rejected',
                providerStatus: 'unconfigured',
                publicIdentity: $request['caller_id'],
                errorMessage: 'Exotel account credentials are not configured.',
            );
        }

        $form = [
            'From' => $request['from'],
            'To' => $request['to'],
            'CallerId' => $request['caller_id'],
            'CallType' => 'trans',
            'CustomField' => $request['custom_field'] ?? $request['request_id'],
            'Record' => ($request['record'] ?? false) ? 'true' : 'false',
        ];

        $callbackUrl = $request['status_callback_url'] ?? $this->defaultCallbackUrl();
        if ($callbackUrl !== null) {
            $form['StatusCallback'] = $callbackUrl;
            $form['StatusCallbackEvents[0]'] = 'terminal';
            $form['StatusCallbackEvents[1]'] = 'answered';
            $form['StatusCallbackContentType'] = 'application/json';
        }

        $timeout = max(2, (int) config('telephony.exotel.timeout_seconds', 10));

        try {
            $client = Http::withBasicAuth($settings['api_key'], $settings['api_token'])
                ->timeout($timeout)
                ->asForm();
            if (($caBundle = TlsBundle::caBundle()) !== null) {
                $client = $client->withOptions(['verify' => $caBundle]);
            }
            $response = $client->post($this->endpoint('Calls/connect.json', $settings), $form);
        } catch (ConnectionException $exception) {
            $message = $this->sanitizeError($exception->getMessage());
            $localTlsOrDns = str_contains($message, 'cURL error 60')
                || str_contains($message, 'cURL error 77')
                || str_contains($message, 'cURL error 6:');

            return new ProviderDispatchResult(
                status: $localTlsOrDns ? 'rejected' : 'uncertain',
                providerStatus: $localTlsOrDns ? 'tls_or_dns_error' : 'connection_timeout',
                publicIdentity: $request['caller_id'],
                errorMessage: $message,
            );
        } catch (Throwable $exception) {
            return new ProviderDispatchResult(
                status: 'uncertain',
                providerStatus: 'transport_error',
                publicIdentity: $request['caller_id'],
                errorMessage: $this->sanitizeError($exception->getMessage()),
            );
        }

        if ($response->serverError()) {
            return new ProviderDispatchResult(
                status: 'uncertain',
                providerStatus: 'http_'.$response->status(),
                publicIdentity: $request['caller_id'],
                errorMessage: $this->extractProviderError($response->json(), 'Exotel temporary server error.'),
            );
        }

        if (! $response->successful()) {
            return new ProviderDispatchResult(
                status: 'rejected',
                providerStatus: 'http_'.$response->status(),
                publicIdentity: $request['caller_id'],
                errorMessage: $this->extractProviderError($response->json(), 'Exotel rejected the call request.'),
            );
        }

        $call = $response->json('Call') ?? $response->json();

        return new ProviderDispatchResult(
            status: 'accepted',
            providerCallId: isset($call['Sid']) ? (string) $call['Sid'] : null,
            providerStatus: isset($call['Status']) ? (string) $call['Status'] : 'queued',
            publicIdentity: $request['caller_id'],
        );
    }

    public function fetchCallDetails(string $providerCallId, ?string $requestId = null): ?NormalizedProviderEvent
    {
        $settings = $this->settings();
        if (! $this->isConfigured($settings) || $providerCallId === '') {
            return null;
        }

        $timeout = max(2, (int) config('telephony.exotel.timeout_seconds', 10));
        $client = Http::withBasicAuth($settings['api_key'], $settings['api_token'])
            ->timeout($timeout);
        if (($caBundle = TlsBundle::caBundle()) !== null) {
            $client = $client->withOptions(['verify' => $caBundle]);
        }
        $response = $client->get($this->endpoint('Calls/'.$providerCallId.'.json'));

        if (! $response->successful()) {
            return null;
        }

        $call = $response->json('Call') ?? $response->json();
        if (! is_array($call)) {
            return null;
        }

        $call['CustomField'] = $call['CustomField'] ?? $requestId;

        return $this->normalizeExotelPayload($call, reconciled: true);
    }

    public function verifyWebhook(Request $request): bool
    {
        $allowedIps = config('telephony.exotel.allowed_ips', []);
        if ($allowedIps !== [] && ! in_array((string) $request->ip(), $allowedIps, true)) {
            return false;
        }

        $secret = config('telephony.webhook_secret');
        if (is_string($secret) && $secret !== '') {
            $provided = $request->header('X-Telephony-Webhook-Token') ?? $request->query('token');
            if (! is_string($provided) || ! hash_equals($secret, $provided)) {
                return false;
            }
        } elseif (app()->isProduction() && $allowedIps === []) {
            return false;
        }

        $payloadSid = $request->input('AccountSid');
        if (is_string($payloadSid) && $payloadSid !== '' && $this->accountKey() !== 'unconfigured') {
            return hash_equals($this->accountKey(), $payloadSid);
        }

        return true;
    }

    public function normalizeWebhook(Request $request): NormalizedProviderEvent
    {
        return $this->normalizeExotelPayload($request->all(), reconciled: false);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function normalizeExotelPayload(array $payload, bool $reconciled): NormalizedProviderEvent
    {
        $rawStatus = strtolower((string) ($payload['Status'] ?? $payload['CallStatus'] ?? 'queued'));
        $rawEventType = strtolower((string) ($payload['EventType'] ?? ''));

        [$normalizedState, $terminalOutcome, $eventType] = match (true) {
            isset($payload['RecordingUrl']) && $rawEventType === 'recording_ready' => ['terminal', 'completed', 'recording_ready'],
            $rawStatus === 'ringing' => ['ringing', null, 'ringing'],
            $rawStatus === 'in-progress' || $rawEventType === 'answered' => ['connected', null, 'answered'],
            $rawStatus === 'completed' => ['terminal', 'completed', 'terminal'],
            $rawStatus === 'busy' => ['terminal', 'busy', 'terminal'],
            $rawStatus === 'no-answer' || $rawStatus === 'no_answer' => ['terminal', 'no_answer', 'terminal'],
            $rawStatus === 'failed' => ['terminal', 'failed', 'terminal'],
            $rawStatus === 'canceled' || $rawStatus === 'cancelled' => ['terminal', 'cancelled', 'terminal'],
            default => ['requested', null, $reconciled ? 'reconciled' : 'initiated'],
        };

        $callId = isset($payload['CallSid'])
            ? (string) $payload['CallSid']
            : (isset($payload['Sid']) ? (string) $payload['Sid'] : null);

        $requestId = isset($payload['CustomField']) && is_string($payload['CustomField']) && $payload['CustomField'] !== ''
            ? $payload['CustomField']
            : null;

        $timestampRaw = $payload['DateUpdated'] ?? $payload['EndTime'] ?? $payload['StartTime'] ?? null;
        $occurredAt = is_string($timestampRaw) && $timestampRaw !== ''
            ? CarbonImmutable::parse($timestampRaw, 'UTC')
            : CarbonImmutable::now('UTC');

        $duration = isset($payload['Duration'])
            ? max(0, (int) $payload['Duration'])
            : (isset($payload['CallDuration']) ? max(0, (int) $payload['CallDuration']) : null);

        $conversationDuration = isset($payload['ConversationDuration'])
            ? max(0, (int) $payload['ConversationDuration'])
            : $duration;

        $eventKey = isset($payload['EventSid']) && is_string($payload['EventSid']) && $payload['EventSid'] !== ''
            ? $payload['EventSid']
            : hash('sha256', implode('|', [
                $this->providerKey(),
                $callId ?? '',
                $rawEventType,
                $rawStatus,
                $occurredAt->toIso8601String(),
                (string) ($duration ?? ''),
                $reconciled ? 'reconcile' : 'webhook',
            ]));

        return new NormalizedProviderEvent(
            provider: $this->providerKey(),
            accountKey: $this->accountKey(),
            eventKey: $eventKey,
            providerCallId: $callId,
            requestId: $requestId,
            eventType: $eventType,
            normalizedState: $normalizedState,
            terminalOutcome: $terminalOutcome,
            providerStatus: $rawStatus,
            occurredAt: $occurredAt,
            durationSeconds: $duration,
            customerDurationSeconds: $conversationDuration,
            recordingRef: isset($payload['RecordingUrl']) ? (string) $payload['RecordingUrl'] : null,
            rawPayload: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function mergeSettings(array $override): array
    {
        $base = $this->settings();

        return [
            'subdomain' => filled($override['subdomain'] ?? null) ? $override['subdomain'] : $base['subdomain'],
            'account_sid' => filled($override['account_sid'] ?? null) ? $override['account_sid'] : $base['account_sid'],
            'api_key' => filled($override['api_key'] ?? null) ? $override['api_key'] : $base['api_key'],
            'api_token' => filled($override['api_token'] ?? null) ? $override['api_token'] : $base['api_token'],
            'numbers' => $base['numbers'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        $primary = config('telephony.exotel', []);
        $fallback = config('readiness.telephony.exotel', []);

        return [
            'subdomain' => $primary['subdomain'] ?: ($fallback['subdomain'] ?? null),
            'account_sid' => $primary['account_sid'] ?: ($fallback['account_sid'] ?? null),
            'api_key' => $primary['api_key'] ?: ($fallback['api_key'] ?? null),
            'api_token' => $primary['api_token'] ?: ($fallback['api_token'] ?? null),
            'numbers' => ($primary['numbers'] ?? []) !== [] ? $primary['numbers'] : ($fallback['numbers'] ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function isConfigured(array $settings): bool
    {
        return filled($settings['subdomain'])
            && filled($settings['account_sid'])
            && filled($settings['api_key'])
            && filled($settings['api_token']);
    }

    private function lastTenDigits(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';

        return Str::length($digits) > 10 ? Str::substr($digits, -10) : $digits;
    }

    /**
     * @param  array<string, mixed>|null  $settingsOverride
     */
    private function endpoint(string $path, ?array $settingsOverride = null): string
    {
        $settings = $settingsOverride ?? $this->settings();

        return 'https://'.$settings['subdomain'].'/v1/Accounts/'.$settings['account_sid'].'/'.ltrim($path, '/');
    }

    private function defaultCallbackUrl(): ?string
    {
        $base = rtrim((string) config('telephony.webhook_base_url', ''), '/');
        if ($base === '') {
            return null;
        }

        $url = $base.'/api/v1/telephony/webhooks/exotel';
        $secret = config('telephony.webhook_secret');
        if (is_string($secret) && $secret !== '') {
            $url .= '?token='.urlencode($secret);
        }

        return $url;
    }

    private function extractProviderError(mixed $json, string $fallback): string
    {
        if (is_array($json)) {
            $message = $json['RestException']['Message'] ?? $json['message'] ?? null;
            if (is_string($message) && $message !== '') {
                return $this->sanitizeError($message);
            }
        }

        return $fallback;
    }

    private function sanitizeError(string $message): string
    {
        $settings = $this->settings();
        $clean = preg_replace('/(https?:\/\/)[^\s@]+@/i', '$1', $message) ?? $message;
        foreach ([$settings['api_key'] ?? null, $settings['api_token'] ?? null, $settings['account_sid'] ?? null] as $secret) {
            if (is_string($secret) && Str::length($secret) > 3) {
                $clean = str_replace($secret, '••••', $clean);
            }
        }

        return Str::limit(trim($clean), 300, '');
    }
}
