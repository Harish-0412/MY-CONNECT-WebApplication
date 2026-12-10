<?php

namespace App\Workflow;

use App\Support\TlsBundle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

final class FcmService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function publicConfig(?stdClass $actor = null): array
    {
        $projectId = (string) config('firebase.project_id', '');
        $vapidKey = config('firebase.fcm.vapid_key');
        $serviceAccount = $this->serviceAccount();

        $activeDevices = 0;
        if ($actor !== null) {
            $activeDevices = DB::table('fcm_device_tokens')
                ->where('organization_id', $actor->organization_id)
                ->where('employee_id', $actor->id)
                ->whereNull('revoked_at')
                ->count();
        }

        return [
            'enabled' => (bool) config('firebase.fcm.enabled', true),
            'server_configured' => $projectId !== '' && $serviceAccount !== null,
            'vapid_configured' => is_string($vapidKey) && trim($vapidKey) !== '',
            'project_id' => $projectId,
            'messaging_sender_id' => config('firebase.messaging_sender_id'),
            'app_id' => config('firebase.app_id'),
            'vapid_key' => is_string($vapidKey) && trim($vapidKey) !== '' ? trim($vapidKey) : null,
            'active_devices' => $activeDevices,
        ];
    }

    public function registerToken(stdClass $actor, string $token, string $platform = 'web', ?string $deviceLabel = null): array
    {
        $cleanToken = trim($token);
        $hash = hash('sha256', $cleanToken);
        $now = now('UTC');
        $label = $deviceLabel !== null ? Str::limit(trim($deviceLabel), 120, '') : null;

        return DB::transaction(function () use ($actor, $cleanToken, $hash, $platform, $label, $now): array {
            $existing = DB::table('fcm_device_tokens')
                ->where('organization_id', $actor->organization_id)
                ->where('employee_id', $actor->id)
                ->where('token_hash', $hash)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                DB::table('fcm_device_tokens')->where('id', $existing->id)->update([
                    'token_encrypted' => Crypt::encryptString($cleanToken),
                    'platform' => $platform,
                    'device_label' => $label ?? $existing->device_label,
                    'last_seen_at' => $now,
                    'revoked_at' => null,
                    'updated_at' => $now,
                ]);
                $id = $existing->id;
            } else {
                $id = (string) Str::ulid();
                DB::table('fcm_device_tokens')->insert([
                    'id' => $id,
                    'organization_id' => $actor->organization_id,
                    'employee_id' => $actor->id,
                    'token_hash' => $hash,
                    'token_encrypted' => Crypt::encryptString($cleanToken),
                    'platform' => $platform,
                    'device_label' => $label,
                    'last_seen_at' => $now,
                    'revoked_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return [
                'id' => $id,
                'platform' => $platform,
                'device_label' => $label,
                'last_seen_at' => $now->toIso8601String(),
                'active_devices' => DB::table('fcm_device_tokens')
                    ->where('organization_id', $actor->organization_id)
                    ->where('employee_id', $actor->id)
                    ->whereNull('revoked_at')
                    ->count(),
            ];
        }, 3);
    }

    public function unregisterToken(stdClass $actor, ?string $token = null): int
    {
        $now = now('UTC');
        $query = DB::table('fcm_device_tokens')
            ->where('organization_id', $actor->organization_id)
            ->where('employee_id', $actor->id)
            ->whereNull('revoked_at');

        if ($token !== null && trim($token) !== '') {
            $query->where('token_hash', hash('sha256', trim($token)));
        }

        return $query->update([
            'revoked_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function revokeForEmployee(string $employeeId): int
    {
        $now = now('UTC');

        return DB::table('fcm_device_tokens')
            ->where('employee_id', $employeeId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);
    }

    /**
     * Dispatch FCM push notifications to all active registered devices for the recipient.
     *
     * @param  array<string, scalar|null>  $data
     * @return array{dispatched: int, delivered: int, failed: int}
     */
    public function dispatchNotification(
        string $notificationKey,
        string $organizationId,
        string $recipientEmployeeId,
        string $title,
        string $body,
        ?string $actionUrl = null,
        array $data = [],
    ): array {
        if (! config('firebase.fcm.enabled', true)) {
            return ['dispatched' => 0, 'delivered' => 0, 'failed' => 0];
        }

        $activeRecipient = DB::table('employees')
            ->where('id', $recipientEmployeeId)
            ->where('organization_id', $organizationId)
            ->where('active', true)
            ->exists();

        if (! $activeRecipient) {
            return ['dispatched' => 0, 'delivered' => 0, 'failed' => 0];
        }

        $devices = DB::table('fcm_device_tokens')
            ->where('organization_id', $organizationId)
            ->where('employee_id', $recipientEmployeeId)
            ->whereNull('revoked_at')
            ->orderByDesc('last_seen_at')
            ->get();

        if ($devices->isEmpty()) {
            return ['dispatched' => 0, 'delivered' => 0, 'failed' => 0];
        }

        $now = now('UTC');
        $attemptBase = DB::table('delivery_logs')
            ->where('notification_id', $notificationKey)
            ->where('channel', 'fcm')
            ->count();

        $projectId = (string) config('firebase.project_id', '');
        $serviceAccount = $this->serviceAccount();
        if ($projectId === '' || $serviceAccount === null) {
            $this->recordLog(
                $notificationKey,
                $organizationId,
                'failed',
                $attemptBase + 1,
                $now,
                'FCM service account credentials are not configured on the server.',
                ['reason' => 'missing_service_account', 'device_count' => $devices->count()],
            );

            return ['dispatched' => 1, 'delivered' => 0, 'failed' => 1];
        }

        $accessToken = $this->accessToken($serviceAccount);
        if ($accessToken === null) {
            $this->recordLog(
                $notificationKey,
                $organizationId,
                'failed',
                $attemptBase + 1,
                $now,
                'Could not obtain a Google OAuth2 access token for FCM.',
                ['reason' => 'oauth_token_failed'],
            );

            return ['dispatched' => 1, 'delivered' => 0, 'failed' => 1];
        }

        $delivered = 0;
        $failed = 0;
        $stringData = $this->stringifyData([
            'notification_id' => $notificationKey,
            'action_url' => $actionUrl ?? '/#communications/inbox',
        ] + $data);

        foreach ($devices as $index => $device) {
            $attempt = $attemptBase + $index + 1;
            $token = $this->decryptToken($device->token_encrypted);
            if ($token === null) {
                $this->revokeDevice($device->id, $now);
                $this->recordLog($notificationKey, $organizationId, 'bounced', $attempt, $now, 'Stored FCM token could not be decrypted.');
                $failed++;

                continue;
            }

            $result = $this->sendToDevice(
                $projectId,
                $accessToken,
                $token,
                $device->platform,
                $title,
                $body,
                $actionUrl,
                $stringData,
            );

            if ($result['ok']) {
                $delivered++;
                DB::table('fcm_device_tokens')->where('id', $device->id)->update(['last_seen_at' => $now, 'updated_at' => $now]);
                $this->recordLog(
                    $notificationKey,
                    $organizationId,
                    'delivered',
                    $attempt,
                    $now,
                    null,
                    ['message_id' => $result['message_id'], 'platform' => $device->platform],
                );
            } else {
                $failed++;
                if ($result['unregistered']) {
                    $this->revokeDevice($device->id, $now);
                }
                $this->recordLog(
                    $notificationKey,
                    $organizationId,
                    $result['unregistered'] ? 'bounced' : 'failed',
                    $attempt,
                    $now,
                    $result['error'],
                    ['status' => $result['status'], 'code' => $result['fcm_code'], 'platform' => $device->platform],
                );
            }
        }

        return [
            'dispatched' => $devices->count(),
            'delivered' => $delivered,
            'failed' => $failed,
        ];
    }

    /**
     * @param  array<string, string>  $data
     * @return array{ok: bool, message_id: ?string, error: ?string, status: ?int, fcm_code: ?string, unregistered: bool}
     */
    private function sendToDevice(
        string $projectId,
        string $accessToken,
        string $deviceToken,
        string $platform,
        string $title,
        string $body,
        ?string $actionUrl,
        array $data,
    ): array {
        $message = [
            'token' => $deviceToken,
            'notification' => [
                'title' => Str::limit($title, 180, '…'),
                'body' => Str::limit($body, 1000, '…'),
            ],
            'data' => $data,
        ];

        if ($platform === 'web' && $actionUrl !== null) {
            $message['webpush'] = [
                'fcm_options' => [
                    'link' => $actionUrl,
                ],
            ];
        }

        $url = 'https://fcm.googleapis.com/v1/projects/'.$projectId.'/messages:send';

        try {
            $response = $this->httpClient()
                ->withToken($accessToken)
                ->post($url, ['message' => $message]);
        } catch (ConnectionException $exception) {
            return [
                'ok' => false,
                'message_id' => null,
                'error' => Str::limit($exception->getMessage(), 300, ''),
                'status' => null,
                'fcm_code' => 'CONNECTION_ERROR',
                'unregistered' => false,
            ];
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'message_id' => null,
                'error' => Str::limit($exception->getMessage(), 300, ''),
                'status' => null,
                'fcm_code' => 'TRANSPORT_ERROR',
                'unregistered' => false,
            ];
        }

        if ($response->successful()) {
            return [
                'ok' => true,
                'message_id' => is_string($response->json('name')) ? $response->json('name') : null,
                'error' => null,
                'status' => $response->status(),
                'fcm_code' => null,
                'unregistered' => false,
            ];
        }

        $fcmCode = null;
        foreach ($response->json('error.details', []) as $detail) {
            if (is_array($detail) && isset($detail['errorCode'])) {
                $fcmCode = (string) $detail['errorCode'];
                break;
            }
        }
        $fcmCode ??= is_string($response->json('error.status')) ? $response->json('error.status') : 'HTTP_'.$response->status();
        $unregistered = in_array($fcmCode, ['UNREGISTERED', 'NOT_FOUND', 'INVALID_ARGUMENT'], true);

        return [
            'ok' => false,
            'message_id' => null,
            'error' => Str::limit((string) ($response->json('error.message') ?? 'FCM rejected the push notification.'), 300, ''),
            'status' => $response->status(),
            'fcm_code' => $fcmCode,
            'unregistered' => $unregistered,
        ];
    }

    /**
     * @return array{client_email: string, private_key: string, token_uri?: string}|null
     */
    private function serviceAccount(): ?array
    {
        $raw = config('firebase.fcm.service_account_json');
        $path = config('firebase.fcm.credentials_path');

        $jsonString = null;
        if (is_string($raw) && trim($raw) !== '') {
            $trimmed = trim($raw);
            $jsonString = str_starts_with($trimmed, '{') ? $trimmed : (base64_decode($trimmed, true) ?: null);
        } elseif (is_string($path) && trim($path) !== '' && is_file($path) && is_readable($path)) {
            $jsonString = file_get_contents($path) ?: null;
        }

        if ($jsonString === null) {
            return null;
        }

        $decoded = json_decode($jsonString, true);
        if (! is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            return null;
        }

        return [
            'client_email' => (string) $decoded['client_email'],
            'private_key' => str_replace('\n', "\n", (string) $decoded['private_key']),
            'token_uri' => is_string($decoded['token_uri'] ?? null) ? $decoded['token_uri'] : self::TOKEN_URL,
        ];
    }

    /**
     * @param  array{client_email: string, private_key: string, token_uri?: string}  $account
     */
    private function accessToken(array $account): ?string
    {
        $cacheKey = 'fcm:oauth:'.hash('sha256', $account['client_email'].'|'.config('firebase.project_id'));

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($account): ?string {
            $now = time();
            $header = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
            $claims = $this->base64Url(json_encode([
                'iss' => $account['client_email'],
                'scope' => self::SCOPE,
                'aud' => $account['token_uri'] ?? self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ], JSON_THROW_ON_ERROR));

            $unsigned = $header.'.'.$claims;
            $signature = '';
            $signed = @openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256);
            if (! $signed) {
                return null;
            }

            $jwt = $unsigned.'.'.$this->base64Url($signature);

            try {
                $response = $this->httpClient()->asForm()->post($account['token_uri'] ?? self::TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);
            } catch (Throwable) {
                return null;
            }

            $token = $response->successful() ? $response->json('access_token') : null;

            return is_string($token) && $token !== '' ? $token : null;
        });
    }

    private function httpClient()
    {
        $timeout = max(2, (int) config('firebase.fcm.timeout_seconds', 8));
        $client = Http::acceptJson()->timeout($timeout);
        if (($caBundle = TlsBundle::caBundle()) !== null) {
            $client = $client->withOptions(['verify' => $caBundle]);
        }

        return $client;
    }

    private function decryptToken(string $encrypted): ?string
    {
        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    private function revokeDevice(string $id, mixed $now): void
    {
        DB::table('fcm_device_tokens')->where('id', $id)->update([
            'revoked_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $providerResponse
     */
    private function recordLog(
        string $notificationKey,
        string $organizationId,
        string $status,
        int $attempt,
        mixed $now,
        ?string $error = null,
        ?array $providerResponse = null,
    ): void {
        DB::table('delivery_logs')->insert([
            'delivery_key' => (string) Str::ulid(),
            'notification_id' => $notificationKey,
            'organization_id' => $organizationId,
            'channel' => 'fcm',
            'status' => $status,
            'error_message' => $error,
            'provider_response' => $providerResponse !== null ? json_encode($providerResponse, JSON_THROW_ON_ERROR) : null,
            'attempt_number' => $attempt,
            'attempted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param  array<string, scalar|null>  $data
     * @return array<string, string>
     */
    private function stringifyData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if ($value !== null) {
                $out[(string) $key] = (string) $value;
            }
        }

        return $out;
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
