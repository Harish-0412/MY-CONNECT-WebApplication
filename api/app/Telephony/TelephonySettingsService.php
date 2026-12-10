<?php

namespace App\Telephony;

use App\Crm\ContactPhones;
use App\Identity\PrivilegedAudit;
use App\Identity\WorkforceAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class TelephonySettingsService
{
    public function __construct(
        private WorkforceAccess $access,
        private ContactPhones $phones,
        private PrivilegedAudit $audit,
    ) {}

    /**
     * Effective telephony & quota configuration for an organization, falling back to config/env defaults.
     *
     * @return array<string, mixed>
     */
    public function resolvedForOrganization(string $organizationId): array
    {
        $row = DB::table('telephony_settings')->where('organization_id', $organizationId)->first();
        $envNumbers = array_values(array_filter(array_map('strval', config('telephony.exotel.numbers', []))));
        $defaultCountry = (string) config('telephony.default_country', 'IN');

        $incoming = $row?->incoming_number ?: (config('telephony.incoming_number') ?: ($envNumbers[0] ?? null));
        $outgoing = $row?->outgoing_number ?: (config('telephony.outgoing_number') ?: ($envNumbers[1] ?? ($envNumbers[0] ?? null)));

        $subdomain = $row?->exotel_subdomain ?: config('telephony.exotel.subdomain');
        $accountSid = $row?->exotel_account_sid ?: config('telephony.exotel.account_sid');
        $apiKey = $row?->exotel_api_key_encrypted ? Crypt::decryptString($row->exotel_api_key_encrypted) : config('telephony.exotel.api_key');
        $apiToken = $row?->exotel_api_token_encrypted ? Crypt::decryptString($row->exotel_api_token_encrypted) : config('telephony.exotel.api_token');
        $webhookSecret = $row?->webhook_secret_encrypted ? Crypt::decryptString($row->webhook_secret_encrypted) : config('telephony.webhook_secret');

        $publicNumbers = array_values(array_unique(array_filter([
            $incoming,
            $outgoing,
            ...$envNumbers,
        ], fn ($n): bool => is_string($n) && trim($n) !== '')));

        $accountMax = max(1, (int) ($row?->account_max_concurrency ?? config('telephony.limits.account_max_concurrency', 10)));
        $headroom = min($accountMax - 1, max(0, (int) ($row?->reserved_inbound_headroom ?? config('telephony.limits.reserved_inbound_headroom', 2))));

        return [
            'organization_id' => $organizationId,
            'provider' => (string) ($row?->provider ?? config('telephony.provider', 'fake')),
            'default_country' => $defaultCountry,
            'incoming_number' => $incoming,
            'outgoing_number' => $outgoing,
            'public_numbers' => $publicNumbers,
            'exotel' => [
                'subdomain' => $subdomain,
                'account_sid' => $accountSid,
                'api_key' => $apiKey,
                'api_token' => $apiToken,
                'credentials_configured' => filled($subdomain) && filled($accountSid) && filled($apiKey) && filled($apiToken),
                'credentials_source' => $row?->exotel_api_key_encrypted ? 'database' : (filled($apiKey) ? 'environment' : 'none'),
            ],
            'webhook_secret' => $webhookSecret,
            'webhook_secret_configured' => filled($webhookSecret),
            'allow_manual_dial' => $row !== null ? (bool) $row->allow_manual_dial : (bool) config('telephony.allow_manual_dial', true),
            'limits' => [
                'account_max_concurrency' => $accountMax,
                'reserved_inbound_headroom' => $headroom,
                'branch_max_concurrency' => max(1, (int) ($row?->branch_max_concurrency ?? config('telephony.limits.branch_max_concurrency', 5))),
                'employee_per_minute' => max(1, (int) ($row?->employee_per_minute ?? config('telephony.limits.employee_per_minute', 5))),
                'employee_daily_calls' => max(1, (int) ($row?->employee_daily_calls ?? config('telephony.limits.employee_daily_calls', 150))),
                'customer_daily_calls' => max(1, (int) ($row?->customer_daily_calls ?? config('telephony.limits.customer_daily_calls', 3))),
                'organization_daily_calls' => max(1, (int) ($row?->organization_daily_calls ?? config('telephony.limits.organization_daily_calls', 5000))),
            ],
            'contact_windows' => [
                'enforce' => $row !== null ? (bool) $row->enforce_contact_windows : (bool) config('telephony.contact_windows.enforce', false),
                'start_hour' => (int) ($row?->contact_window_start ?? config('telephony.contact_windows.start_hour', 9)),
                'end_hour' => (int) ($row?->contact_window_end ?? config('telephony.contact_windows.end_hour', 21)),
            ],
            'revision' => (int) ($row?->revision ?? 1),
            'updated_at' => $row?->updated_at ? Carbon::parse($row->updated_at, 'UTC')->toISOString() : null,
        ];
    }

    /**
     * Sanitized payload safe for the Super Admin configuration screen (never exposes secrets).
     *
     * @return array<string, mixed>
     */
    public function show(stdClass $actor): array
    {
        $this->access->authorize($actor, 'governance.manage');

        return $this->present($this->resolvedForOrganization($actor->organization_id));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(stdClass $actor, array $input): array
    {
        $this->access->authorize($actor, 'governance.manage');

        $country = strtoupper((string) ($input['country'] ?? config('telephony.default_country', 'IN')));
        $incoming = isset($input['incoming_number']) && trim((string) $input['incoming_number']) !== ''
            ? $this->normalizeVirtualNumber((string) $input['incoming_number'], $country, 'incoming_number')
            : null;
        $outgoing = isset($input['outgoing_number']) && trim((string) $input['outgoing_number']) !== ''
            ? $this->normalizeVirtualNumber((string) $input['outgoing_number'], $country, 'outgoing_number')
            : null;

        if ($incoming !== null && $outgoing !== null && $this->tailTen($incoming) === $this->tailTen($outgoing)) {
            throw ValidationException::withMessages([
                'outgoing_number' => 'Incoming and outgoing virtual numbers must be two distinct central numbers.',
            ]);
        }

        $accountMax = (int) $input['account_max_concurrency'];
        $headroom = (int) $input['reserved_inbound_headroom'];
        if ($headroom >= $accountMax) {
            throw ValidationException::withMessages([
                'reserved_inbound_headroom' => 'Reserved inbound headroom must leave at least 1 slot below account max concurrency.',
            ]);
        }

        $startHour = (int) $input['contact_window_start'];
        $endHour = (int) $input['contact_window_end'];
        if ($startHour >= $endHour) {
            throw ValidationException::withMessages([
                'contact_window_end' => 'Contact window end hour must be after the start hour.',
            ]);
        }

        DB::transaction(function () use ($actor, $input, $incoming, $outgoing, $accountMax, $headroom, $startHour, $endHour): void {
            $existing = DB::table('telephony_settings')
                ->where('organization_id', $actor->organization_id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && isset($input['revision'])) {
                abort_unless((int) $existing->revision === (int) $input['revision'], 409, 'Telephony settings changed. Reload and try again.');
            }

            $now = now('UTC');
            $data = [
                'provider' => $input['provider'],
                'incoming_number' => $incoming,
                'outgoing_number' => $outgoing,
                'exotel_subdomain' => isset($input['exotel_subdomain']) && trim((string) $input['exotel_subdomain']) !== ''
                    ? trim((string) $input['exotel_subdomain'])
                    : null,
                'exotel_account_sid' => isset($input['exotel_account_sid']) && trim((string) $input['exotel_account_sid']) !== ''
                    ? trim((string) $input['exotel_account_sid'])
                    : null,
                'allow_manual_dial' => (bool) $input['allow_manual_dial'],
                'account_max_concurrency' => $accountMax,
                'reserved_inbound_headroom' => $headroom,
                'branch_max_concurrency' => (int) $input['branch_max_concurrency'],
                'employee_per_minute' => (int) $input['employee_per_minute'],
                'employee_daily_calls' => (int) $input['employee_daily_calls'],
                'customer_daily_calls' => (int) $input['customer_daily_calls'],
                'organization_daily_calls' => (int) $input['organization_daily_calls'],
                'enforce_contact_windows' => (bool) $input['enforce_contact_windows'],
                'contact_window_start' => $startHour,
                'contact_window_end' => $endHour,
                'updated_by_employee_id' => $actor->id,
                'updated_at' => $now,
            ];

            if (! empty($input['exotel_api_key'])) {
                $data['exotel_api_key_encrypted'] = Crypt::encryptString(trim((string) $input['exotel_api_key']));
            }
            if (! empty($input['exotel_api_token'])) {
                $data['exotel_api_token_encrypted'] = Crypt::encryptString(trim((string) $input['exotel_api_token']));
            }
            if (! empty($input['webhook_secret'])) {
                $data['webhook_secret_encrypted'] = Crypt::encryptString(trim((string) $input['webhook_secret']));
            }

            if ($existing === null) {
                DB::table('telephony_settings')->insert($data + [
                    'organization_id' => $actor->organization_id,
                    'revision' => 1,
                    'created_at' => $now,
                ]);
            } else {
                DB::table('telephony_settings')
                    ->where('organization_id', $actor->organization_id)
                    ->update($data + ['revision' => ((int) $existing->revision) + 1]);
            }

            $this->audit->structure(
                $actor,
                'telephony_settings',
                $actor->organization_id,
                null,
                'updated',
                trim((string) $input['reason']),
            );
        }, 3);

        return $this->show($actor);
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @return array<string, mixed>
     */
    private function present(array $resolved): array
    {
        return [
            'organization_id' => $resolved['organization_id'],
            'provider' => $resolved['provider'],
            'incoming_number' => $resolved['incoming_number'],
            'outgoing_number' => $resolved['outgoing_number'],
            'exotel_subdomain' => $resolved['exotel']['subdomain'],
            'exotel_account_sid' => $resolved['exotel']['account_sid'],
            'exotel_credentials_configured' => $resolved['exotel']['credentials_configured'],
            'exotel_credentials_source' => $resolved['exotel']['credentials_source'],
            'webhook_secret_configured' => $resolved['webhook_secret_configured'],
            'allow_manual_dial' => $resolved['allow_manual_dial'],
            'limits' => $resolved['limits'],
            'contact_windows' => $resolved['contact_windows'],
            'revision' => $resolved['revision'],
            'updated_at' => $resolved['updated_at'],
        ];
    }

    private function normalizeVirtualNumber(string $raw, string $country, string $field): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (Str::length($digits) >= 8 && Str::length($digits) <= 15 && str_starts_with($digits, '0')) {
            return '+91'.ltrim($digits, '0');
        }

        try {
            return $this->phones->normalize($raw, $country);
        } catch (ValidationException) {
            throw ValidationException::withMessages([
                $field => 'Enter a valid virtual phone number (e.g. +918047286302 or 08047286302).',
            ]);
        }
    }

    private function tailTen(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';

        return Str::length($digits) > 10 ? Str::substr($digits, -10) : $digits;
    }
}
