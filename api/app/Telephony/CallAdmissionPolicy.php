<?php

namespace App\Telephony;

use App\Crm\PrivacyCases;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class CallAdmissionPolicy
{
    public function __construct(
        private PrivacyCases $privacy,
        private TelephonySettingsService $settings,
    ) {}

    public function assertDestinationAllowed(string $normalizedDestination): void
    {
        foreach (config('telephony.blocked_dial_prefixes', []) as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($normalizedDestination, $prefix)) {
                throw ValidationException::withMessages([
                    'destination' => 'This destination prefix is blocked by calling policy.',
                ]);
            }
        }

        $patterns = config('telephony.allowed_dial_patterns', []);
        if ($patterns !== []) {
            $matched = false;
            foreach ($patterns as $pattern) {
                if (is_string($pattern) && preg_match($pattern, $normalizedDestination) === 1) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                throw ValidationException::withMessages([
                    'destination' => 'This destination is outside the approved domestic dial allowlist.',
                ]);
            }
        }
    }

    public function assertContactWindow(string $timezone, CarbonImmutable $now, string $purpose, ?array $resolvedSettings = null): void
    {
        $window = $resolvedSettings['contact_windows'] ?? config('telephony.contact_windows', []);
        if (! ($window['enforce'] ?? false)) {
            return;
        }

        // Scheduled callbacks requested by the customer are still subject to explicit opt-out/suppression,
        // while outbound marketing/follow-up dials respect the configured business calling window.
        $localHour = (int) $now->setTimezone($timezone)->format('G');
        $start = (int) ($window['start_hour'] ?? 9);
        $end = (int) ($window['end_hour'] ?? 21);

        if ($localHour < $start || $localHour >= $end) {
            throw ValidationException::withMessages([
                'purpose' => sprintf('Outbound calling is restricted to %02d:00–%02d:00 (%s).', $start, $end, $timezone),
            ]);
        }
    }

    public function assertContactPolicy(
        string $organizationId,
        string $normalizedDestination,
        ?string $contactId,
        string $purpose,
        CarbonImmutable $now,
    ): void {
        if ($this->privacy->suppressed($organizationId, $normalizedDestination) !== null) {
            throw ValidationException::withMessages([
                'destination' => 'Calling is blocked by contact policy.',
            ]);
        }

        if ($contactId === null) {
            return;
        }

        $preferencePurpose = $purpose === 'callback' ? 'service' : 'marketing';
        $blockedPreference = DB::table('crm_contact_preferences')
            ->where('contact_id', $contactId)
            ->where('channel', 'call')
            ->whereIn('purpose', [$preferencePurpose, 'marketing'])
            ->whereIn('state', ['opted_out', 'withdrawn'])
            ->where(function ($query) use ($now): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now->format('Y-m-d H:i:s.u'));
            })
            ->exists();

        if ($blockedPreference) {
            throw ValidationException::withMessages([
                'destination' => 'Calling is blocked by contact preferences.',
            ]);
        }

        if ($purpose !== 'callback') {
            $contact = DB::table('crm_contacts')
                ->where('id', $contactId)
                ->first(['dnd_status', 'dnd_checked_at']);

            if ($contact !== null && $contact->dnd_status === 'dnd') {
                throw ValidationException::withMessages([
                    'destination' => 'Calling is blocked by DND registration.',
                ]);
            }

            if (config('telephony.dnd.require_fresh_scrub', false)) {
                $freshAfter = $now->subDays(max(1, (int) config('telephony.dnd.freshness_days', 7)));
                $checkedAt = $contact?->dnd_checked_at !== null
                    ? CarbonImmutable::parse($contact->dnd_checked_at, 'UTC')
                    : null;

                if ($contact?->dnd_status !== 'clear' || $checkedAt === null || $checkedAt->lt($freshAfter)) {
                    throw ValidationException::withMessages([
                        'destination' => 'DND screening is missing or expired for this contact.',
                    ]);
                }
            }
        }
    }

    public function assertCapacityAndLimits(
        stdClass $actor,
        ?string $leadId,
        ?string $phoneIndexId,
        ?string $branchId,
        string $localDay,
        CarbonImmutable $now,
        ?array $resolvedSettings = null,
    ): void {
        // Serialize capacity and quota reservations per organization.
        DB::table('organizations')->where('id', $actor->organization_id)->lockForUpdate()->first();
        $resolvedSettings ??= $this->settings->resolvedForOrganization($actor->organization_id);
        $limits = $resolvedSettings['limits'];

        $activeSession = DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->where('employee_id', $actor->id)
            ->where('state', '!=', 'terminal')
            ->exists();

        $activeAdmission = DB::table('call_admissions')
            ->where('organization_id', $actor->organization_id)
            ->where('employee_id', $actor->id)
            ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
            ->exists();

        if ($activeSession || $activeAdmission) {
            abort(409, 'Finish or reconcile your active call before placing another.');
        }

        $pendingDisposition = DB::table('call_dispositions')
            ->where('organization_id', $actor->organization_id)
            ->where('accountable_employee_id', $actor->id)
            ->where('status', 'pending')
            ->exists();

        if ($pendingDisposition) {
            abort(409, 'Complete your pending call disposition before placing another call.');
        }

        if ($leadId !== null && DB::table('call_admissions')->where('lead_id', $leadId)->whereIn('status', ['reserved', 'dispatched', 'uncertain'])->exists()) {
            abort(409, 'Another call is already active on this lead.');
        }

        if ($phoneIndexId !== null && DB::table('call_admissions')->where('phone_index_id', $phoneIndexId)->whereIn('status', ['reserved', 'dispatched', 'uncertain'])->exists()) {
            abort(409, 'This destination currently has an active call or pending reconciliation.');
        }

        $maxAccount = max(1, (int) ($limits['account_max_concurrency'] ?? 10));
        $inboundHeadroom = max(0, (int) ($limits['reserved_inbound_headroom'] ?? 2));
        $activeOutbound = DB::table('call_admissions')
            ->where('organization_id', $actor->organization_id)
            ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
            ->count();
        $activeInbound = DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->where('direction', 'inbound')
            ->where('state', '!=', 'terminal')
            ->count();

        $outboundBudget = max(0, $maxAccount - max($inboundHeadroom, $activeInbound));
        if ($activeOutbound >= $outboundBudget) {
            abort(429, 'Account outbound capacity is reserved for inbound traffic. Try again shortly.');
        }

        if ($branchId !== null) {
            $branchMax = max(1, (int) ($limits['branch_max_concurrency'] ?? 5));
            $branchActive = DB::table('call_admissions')
                ->where('organization_id', $actor->organization_id)
                ->where('branch_id', $branchId)
                ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
                ->count();
            if ($branchActive >= $branchMax) {
                abort(429, 'Branch concurrent call limit reached. Try again shortly.');
            }
        }

        $perMinute = max(1, (int) ($limits['employee_per_minute'] ?? 5));
        $recentCalls = DB::table('call_admissions')
            ->where('employee_id', $actor->id)
            ->where('status', '!=', 'rejected')
            ->where('reserved_at', '>=', $now->subMinute()->format('Y-m-d H:i:s.u'))
            ->count();
        if ($recentCalls >= $perMinute) {
            abort(429, 'Dial rate limit reached. Wait briefly before placing another call.');
        }

        $employeeDailyCap = max(1, (int) ($limits['employee_daily_calls'] ?? 150));
        $employeeDaily = DB::table('call_admissions')
            ->where('employee_id', $actor->id)
            ->where('local_day', $localDay)
            ->where('status', '!=', 'rejected')
            ->count();
        if ($employeeDaily >= $employeeDailyCap) {
            abort(429, 'Daily outbound call limit reached for your profile.');
        }

        if ($phoneIndexId !== null) {
            $customerDailyCap = max(1, (int) ($limits['customer_daily_calls'] ?? 3));
            $customerDaily = DB::table('call_admissions')
                ->where('organization_id', $actor->organization_id)
                ->where('phone_index_id', $phoneIndexId)
                ->where('local_day', $localDay)
                ->where('status', '!=', 'rejected')
                ->count();
            if ($customerDaily >= $customerDailyCap) {
                abort(429, 'Contact attempt limit reached for today.');
            }
        }

        $orgDailyCap = max(1, (int) ($limits['organization_daily_calls'] ?? 5000));
        $orgDaily = DB::table('call_admissions')
            ->where('organization_id', $actor->organization_id)
            ->where('local_day', $localDay)
            ->where('status', '!=', 'rejected')
            ->count();
        if ($orgDaily >= $orgDailyCap) {
            abort(429, 'Organization daily outbound call cap reached.');
        }
    }

    public function context(stdClass $actor, array $permissions): array
    {
        $timezone = DB::table('organizations')->where('id', $actor->organization_id)->value('timezone') ?: 'UTC';
        $localDay = CarbonImmutable::now('UTC')->setTimezone($timezone)->format('Y-m-d');
        $resolvedSettings = $this->settings->resolvedForOrganization($actor->organization_id);
        $limits = $resolvedSettings['limits'];

        $employeeDailyUsed = DB::table('call_admissions')
            ->where('employee_id', $actor->id)
            ->where('local_day', $localDay)
            ->where('status', '!=', 'rejected')
            ->count();

        $activeCallId = DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->where('employee_id', $actor->id)
            ->where('state', '!=', 'terminal')
            ->value('id');

        $pendingDispositions = DB::table('call_dispositions')
            ->where('organization_id', $actor->organization_id)
            ->where('accountable_employee_id', $actor->id)
            ->where('status', 'pending')
            ->count();

        $maxAccount = max(1, (int) ($limits['account_max_concurrency'] ?? 10));
        $headroom = max(0, (int) ($limits['reserved_inbound_headroom'] ?? 2));
        $activeOutbound = DB::table('call_admissions')
            ->where('organization_id', $actor->organization_id)
            ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
            ->count();
        $activeInbound = DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->where('direction', 'inbound')
            ->where('state', '!=', 'terminal')
            ->count();

        $endpointRaw = $actor->endpoint !== null ? Crypt::decryptString($actor->endpoint) : null;
        $digits = $endpointRaw !== null ? (preg_replace('/\D+/', '', $endpointRaw) ?? '') : '';
        $endpointMasked = $endpointRaw === null
            ? null
            : (Str::length($digits) >= 4 ? '••••'.Str::substr($digits, -4) : '••••');

        $endpointIsCallerId = $endpointRaw !== null && $this->isPublicNumber($endpointRaw, $actor->organization_id);

        return [
            'timezone' => $timezone,
            'provider' => $resolvedSettings['provider'],
            'incoming_number' => $resolvedSettings['incoming_number'],
            'outgoing_number' => $resolvedSettings['outgoing_number'],
            'endpoint_configured' => $actor->endpoint !== null,
            'endpoint_masked' => $endpointMasked,
            'endpoint_is_caller_id' => $endpointIsCallerId,
            'manual_dial_allowed' => (bool) $resolvedSettings['allow_manual_dial']
                && in_array('telephony.manual_dial', $permissions, true),
            'active_call_id' => $activeCallId,
            'pending_dispositions' => $pendingDispositions,
            'employee_daily_used' => $employeeDailyUsed,
            'employee_daily_limit' => (int) ($limits['employee_daily_calls'] ?? 150),
            'account_active_outbound' => $activeOutbound,
            'account_active_inbound' => $activeInbound,
            'account_max_concurrency' => $maxAccount,
            'account_outbound_capacity' => max(0, $maxAccount - max($headroom, $activeInbound)),
            'reserved_inbound_headroom' => $headroom,
            'branch_max_concurrency' => (int) ($limits['branch_max_concurrency'] ?? 5),
        ];
    }

    public function isPublicNumber(string $number, ?string $organizationId = null): bool
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';
        $lastTen = Str::length($digits) > 10 ? Str::substr($digits, -10) : $digits;
        if ($lastTen === '') {
            return false;
        }

        $publicNumbers = $organizationId !== null
            ? $this->settings->resolvedForOrganization($organizationId)['public_numbers']
            : config('telephony.exotel.numbers', []);

        foreach ($publicNumbers as $pub) {
            $pubDigits = preg_replace('/\D+/', '', (string) $pub) ?? '';
            $pubLastTen = Str::length($pubDigits) > 10 ? Str::substr($pubDigits, -10) : $pubDigits;
            if ($pubLastTen !== '' && $pubLastTen === $lastTen) {
                return true;
            }
        }

        return false;
    }
}
