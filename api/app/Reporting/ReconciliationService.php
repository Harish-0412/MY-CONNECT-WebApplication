<?php

namespace App\Reporting;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class ReconciliationService
{
    /**
     * Ingest actual provider usage records (never inventing provider costs when omitted).
     *
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    public function ingestUsageRecords(stdClass $actor, array $records, ?string $batchId = null): array
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $inserted = 0;
        $updated = 0;

        DB::transaction(function () use ($actor, $records, $batchId, $now, &$inserted, &$updated): void {
            foreach ($records as $record) {
                $provider = (string) $record['provider'];
                $accountKey = (string) $record['provider_account_key'];
                $callId = (string) $record['provider_call_id'];

                $existing = DB::table('provider_usage_records')
                    ->where('organization_id', $actor->organization_id)
                    ->where('provider', $provider)
                    ->where('provider_account_key', $accountKey)
                    ->where('provider_call_id', $callId)
                    ->first();

                $payload = [
                    'direction' => (string) ($record['direction'] ?? 'outbound'),
                    'provider_status' => (string) $record['provider_status'],
                    'usage_period_start' => CarbonImmutable::parse((string) $record['usage_period_start'], 'UTC')->format('Y-m-d H:i:s.u'),
                    'usage_period_end' => CarbonImmutable::parse((string) $record['usage_period_end'], 'UTC')->format('Y-m-d H:i:s.u'),
                    'duration_seconds' => max(0, (int) $record['duration_seconds']),
                    'billable_duration_seconds' => isset($record['billable_duration_seconds']) ? max(0, (int) $record['billable_duration_seconds']) : null,
                    'provider_cost' => array_key_exists('provider_cost', $record) && $record['provider_cost'] !== null
                        ? number_format((float) $record['provider_cost'], 4, '.', '')
                        : null,
                    'currency' => $record['currency'] ?? null,
                    'raw_payload_encrypted' => Crypt::encryptString(json_encode($record, JSON_THROW_ON_ERROR)),
                    'source_batch_id' => $batchId,
                ];

                if ($existing) {
                    DB::table('provider_usage_records')->where('id', $existing->id)->update($payload);
                    $updated++;
                } else {
                    DB::table('provider_usage_records')->insert($payload + [
                        'id' => (string) Str::ulid(),
                        'organization_id' => $actor->organization_id,
                        'provider' => $provider,
                        'provider_account_key' => $accountKey,
                        'provider_call_id' => $callId,
                        'created_at' => $now,
                    ]);
                    $inserted++;
                }
            }
        }, 3);

        return ['inserted' => $inserted, 'updated' => $updated];
    }

    /**
     * Reconcile internal call_sessions against provider_usage_records and provider_event_inbox anomalies.
     *
     * @return array<string, mixed>
     */
    public function runUsageReconciliation(stdClass $actor, string $fromDate, string $toDate): array
    {
        $timezone = DB::table('organizations')->where('id', $actor->organization_id)->value('timezone') ?: 'UTC';
        $startUtc = CarbonImmutable::parse($fromDate, $timezone)->startOfDay()->utc();
        $endUtc = CarbonImmutable::parse($toDate, $timezone)->addDay()->startOfDay()->utc();
        $startStr = $startUtc->format('Y-m-d H:i:s.u');
        $endStr = $endUtc->format('Y-m-d H:i:s.u');

        return DB::transaction(function () use ($actor, $startStr, $endStr, $fromDate, $toDate): array {
            DB::table('usage_reconciliations')
                ->where('organization_id', $actor->organization_id)
                ->where('usage_period_start', '>=', $startStr)
                ->where('usage_period_start', '<', $endStr)
                ->delete();

            $sessions = DB::table('call_sessions')
                ->where('organization_id', $actor->organization_id)
                ->where('requested_at', '>=', $startStr)
                ->where('requested_at', '<', $endStr)
                ->get();

            $providerRecords = DB::table('provider_usage_records')
                ->where('organization_id', $actor->organization_id)
                ->where('usage_period_start', '>=', $startStr)
                ->where('usage_period_start', '<', $endStr)
                ->get();

            $byCallKey = [];
            foreach ($providerRecords as $pr) {
                $byCallKey[$pr->provider.'|'.$pr->provider_account_key.'|'.$pr->provider_call_id] = $pr;
            }

            $rateCards = DB::table('provider_rate_cards')
                ->where('organization_id', $actor->organization_id)
                ->where('active', true)
                ->get();

            $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
            $counts = [
                'matched' => 0,
                'missing_internal' => 0,
                'missing_provider' => 0,
                'duplicate_event' => 0,
                'duration_mismatch' => 0,
                'cost_mismatch' => 0,
            ];
            $rows = [];
            $matchedProviderIds = [];

            foreach ($sessions as $session) {
                $key = $session->provider_call_id !== null
                    ? $session->provider.'|'.$session->provider_account_key.'|'.$session->provider_call_id
                    : null;
                $providerRecord = $key !== null ? ($byCallKey[$key] ?? null) : null;

                if ($providerRecord === null) {
                    $discrepancy = 'missing_provider';
                    $counts[$discrepancy]++;
                    $rows[] = [
                        'id' => (string) Str::ulid(),
                        'organization_id' => $actor->organization_id,
                        'usage_period_start' => $session->requested_at,
                        'usage_period_end' => $session->ended_at ?? $session->requested_at,
                        'provider' => $session->provider,
                        'provider_account_key' => $session->provider_account_key,
                        'call_session_id' => $session->id,
                        'provider_usage_record_id' => null,
                        'provider_call_id' => $session->provider_call_id,
                        'discrepancy_type' => $discrepancy,
                        'internal_direction' => $session->direction,
                        'provider_direction' => null,
                        'internal_status' => $session->terminal_outcome ?? $session->state,
                        'provider_status' => $session->provider_status,
                        'internal_duration_seconds' => $session->customer_duration_seconds ?? $session->duration_seconds,
                        'provider_duration_seconds' => null,
                        'billable_duration_seconds' => null,
                        'calculated_cost' => $this->estimateCallCost($rateCards, $session->provider, $session->provider_account_key, $session->direction, $session->customer_duration_seconds ?? $session->duration_seconds ?? 0),
                        'provider_cost' => null,
                        'resolution_status' => 'unresolved',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    continue;
                }

                $matchedProviderIds[$providerRecord->id] = true;
                $internalDur = (int) ($session->customer_duration_seconds ?? $session->duration_seconds ?? 0);
                $providerDur = (int) $providerRecord->duration_seconds;
                $billableDur = $providerRecord->billable_duration_seconds !== null ? (int) $providerRecord->billable_duration_seconds : null;

                $calcCost = $this->estimateCallCost(
                    $rateCards,
                    $providerRecord->provider,
                    $providerRecord->provider_account_key,
                    $providerRecord->direction,
                    $billableDur ?? $providerDur,
                );
                $provCost = $providerRecord->provider_cost !== null ? (float) $providerRecord->provider_cost : null;

                $discrepancy = 'matched';
                if (abs($internalDur - $providerDur) > 2) {
                    $discrepancy = 'duration_mismatch';
                } elseif ($calcCost !== null && $provCost !== null && abs((float) $calcCost - $provCost) > 0.01) {
                    $discrepancy = 'cost_mismatch';
                }

                $counts[$discrepancy]++;
                $rows[] = [
                    'id' => (string) Str::ulid(),
                    'organization_id' => $actor->organization_id,
                    'usage_period_start' => $session->requested_at,
                    'usage_period_end' => $providerRecord->usage_period_end,
                    'provider' => $session->provider,
                    'provider_account_key' => $session->provider_account_key,
                    'call_session_id' => $session->id,
                    'provider_usage_record_id' => $providerRecord->id,
                    'provider_call_id' => $providerRecord->provider_call_id,
                    'discrepancy_type' => $discrepancy,
                    'internal_direction' => $session->direction,
                    'provider_direction' => $providerRecord->direction,
                    'internal_status' => $session->terminal_outcome ?? $session->state,
                    'provider_status' => $providerRecord->provider_status,
                    'internal_duration_seconds' => $internalDur,
                    'provider_duration_seconds' => $providerDur,
                    'billable_duration_seconds' => $billableDur,
                    'calculated_cost' => $calcCost,
                    'provider_cost' => $providerRecord->provider_cost,
                    'resolution_status' => $discrepancy === 'matched' ? 'resolved' : 'unresolved',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($providerRecords as $pr) {
                if (isset($matchedProviderIds[$pr->id])) {
                    continue;
                }
                $counts['missing_internal']++;
                $calcCost = $this->estimateCallCost($rateCards, $pr->provider, $pr->provider_account_key, $pr->direction, (int) ($pr->billable_duration_seconds ?? $pr->duration_seconds));
                $rows[] = [
                    'id' => (string) Str::ulid(),
                    'organization_id' => $actor->organization_id,
                    'usage_period_start' => $pr->usage_period_start,
                    'usage_period_end' => $pr->usage_period_end,
                    'provider' => $pr->provider,
                    'provider_account_key' => $pr->provider_account_key,
                    'call_session_id' => null,
                    'provider_usage_record_id' => $pr->id,
                    'provider_call_id' => $pr->provider_call_id,
                    'discrepancy_type' => 'missing_internal',
                    'internal_direction' => null,
                    'provider_direction' => $pr->direction,
                    'internal_status' => null,
                    'provider_status' => $pr->provider_status,
                    'internal_duration_seconds' => null,
                    'provider_duration_seconds' => (int) $pr->duration_seconds,
                    'billable_duration_seconds' => $pr->billable_duration_seconds !== null ? (int) $pr->billable_duration_seconds : null,
                    'calculated_cost' => $calcCost,
                    'provider_cost' => $pr->provider_cost,
                    'resolution_status' => 'unresolved',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // Flag provider_event_inbox duplicate/reprocessed anomalies linked to org call sessions
            $sessionCallIds = $sessions->pluck('provider_call_id')->filter()->unique()->values()->all();
            if ($sessionCallIds !== []) {
                $dupInbox = DB::table('provider_event_inbox')
                    ->whereIn('provider_call_id', $sessionCallIds)
                    ->where('attempts', '>', 1)
                    ->get();
                foreach ($dupInbox as $dup) {
                    $counts['duplicate_event']++;
                    $matchedSession = $sessions->firstWhere('provider_call_id', $dup->provider_call_id);
                    $rows[] = [
                        'id' => (string) Str::ulid(),
                        'organization_id' => $actor->organization_id,
                        'usage_period_start' => $dup->received_at,
                        'usage_period_end' => $dup->processed_at ?? $dup->received_at,
                        'provider' => $dup->provider,
                        'provider_account_key' => $dup->provider_account_key,
                        'call_session_id' => $matchedSession?->id,
                        'provider_usage_record_id' => null,
                        'provider_call_id' => $dup->provider_call_id,
                        'discrepancy_type' => 'duplicate_event',
                        'internal_direction' => $matchedSession?->direction,
                        'provider_direction' => null,
                        'internal_status' => $matchedSession?->state,
                        'provider_status' => $dup->event_type,
                        'internal_duration_seconds' => null,
                        'provider_duration_seconds' => null,
                        'billable_duration_seconds' => null,
                        'calculated_cost' => null,
                        'provider_cost' => null,
                        'resolution_status' => 'unresolved',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('usage_reconciliations')->insert($chunk);
            }

            return [
                'from' => $fromDate,
                'to' => $toDate,
                'counts' => $counts,
                'total_entries' => count($rows),
            ];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function listUsageReconciliations(stdClass $actor, array $input): array
    {
        $page = DB::table('usage_reconciliations')
            ->where('organization_id', $actor->organization_id)
            ->when(isset($input['discrepancy_type']), fn ($q) => $q->where('discrepancy_type', $input['discrepancy_type']))
            ->when(isset($input['resolution_status']), fn ($q) => $q->where('resolution_status', $input['resolution_status']))
            ->orderByDesc('usage_period_start')
            ->paginate(25);

        return [
            'data' => collect($page->items())->map(fn (stdClass $r): array => [
                'id' => $r->id,
                'provider' => $r->provider,
                'provider_account_key' => $r->provider_account_key,
                'call_session_id' => $r->call_session_id,
                'provider_call_id' => $r->provider_call_id,
                'discrepancy_type' => $r->discrepancy_type,
                'internal_direction' => $r->internal_direction,
                'provider_direction' => $r->provider_direction,
                'internal_status' => $r->internal_status,
                'provider_status' => $r->provider_status,
                'internal_duration_seconds' => $r->internal_duration_seconds !== null ? (int) $r->internal_duration_seconds : null,
                'provider_duration_seconds' => $r->provider_duration_seconds !== null ? (int) $r->provider_duration_seconds : null,
                'billable_duration_seconds' => $r->billable_duration_seconds !== null ? (int) $r->billable_duration_seconds : null,
                'calculated_cost' => $r->calculated_cost !== null ? (float) $r->calculated_cost : null,
                'provider_cost' => $r->provider_cost !== null ? (float) $r->provider_cost : null,
                'resolution_status' => $r->resolution_status,
                'resolution_note' => $r->resolution_note,
                'usage_period_start' => CarbonImmutable::parse($r->usage_period_start, 'UTC')->toIso8601String(),
            ])->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveRateCard(stdClass $actor, array $input): array
    {
        $id = (string) Str::ulid();
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('provider_rate_cards')->insert([
            'id' => $id,
            'organization_id' => $actor->organization_id,
            'provider' => (string) $input['provider'],
            'provider_account_key' => (string) $input['provider_account_key'],
            'usage_category' => (string) $input['usage_category'],
            'rate_per_minute' => number_format((float) $input['rate_per_minute'], 4, '.', ''),
            'billing_unit_seconds' => (int) ($input['billing_unit_seconds'] ?? 60),
            'currency' => (string) ($input['currency'] ?? 'INR'),
            'effective_from' => (string) $input['effective_from'],
            'effective_to' => $input['effective_to'] ?? null,
            'active' => true,
            'created_by' => $actor->id,
            'created_at' => $now,
        ]);

        return (array) DB::table('provider_rate_cards')->where('id', $id)->first();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function reconcileBilling(stdClass $actor, array $input): array
    {
        $fromDate = (string) $input['billing_period_start'];
        $toDate = (string) $input['billing_period_end'];
        $provider = (string) $input['provider'];
        $accountKey = (string) $input['provider_account_key'];
        $category = (string) $input['usage_category'];
        $providerReported = array_key_exists('provider_reported_amount', $input) && $input['provider_reported_amount'] !== null
            ? (float) $input['provider_reported_amount']
            : null;

        $timezone = DB::table('organizations')->where('id', $actor->organization_id)->value('timezone') ?: 'UTC';
        $startStr = CarbonImmutable::parse($fromDate, $timezone)->startOfDay()->utc()->format('Y-m-d H:i:s.u');
        $endStr = CarbonImmutable::parse($toDate, $timezone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s.u');

        $direction = $category === 'inbound_voice' ? 'inbound' : 'outbound';

        $providerUsage = DB::table('provider_usage_records')
            ->where('organization_id', $actor->organization_id)
            ->where('provider', $provider)
            ->where('provider_account_key', $accountKey)
            ->where('direction', $direction)
            ->where('usage_period_start', '>=', $startStr)
            ->where('usage_period_start', '<', $endStr)
            ->get();

        $totalSeconds = 0;
        $providerSumCost = 0.0;
        $hasProviderCost = false;

        if ($providerUsage->isNotEmpty()) {
            foreach ($providerUsage as $u) {
                $totalSeconds += (int) ($u->billable_duration_seconds ?? $u->duration_seconds);
                if ($u->provider_cost !== null) {
                    $hasProviderCost = true;
                    $providerSumCost += (float) $u->provider_cost;
                }
            }
        } else {
            $internalSeconds = (int) DB::table('call_sessions')
                ->where('organization_id', $actor->organization_id)
                ->where('provider', $provider)
                ->where('provider_account_key', $accountKey)
                ->where('direction', $direction)
                ->where('requested_at', '>=', $startStr)
                ->where('requested_at', '<', $endStr)
                ->sum(DB::raw('COALESCE(customer_duration_seconds, duration_seconds, 0)'));
            $totalSeconds = $internalSeconds;
        }

        $rateCard = DB::table('provider_rate_cards')
            ->where('organization_id', $actor->organization_id)
            ->where('provider', $provider)
            ->where('provider_account_key', $accountKey)
            ->where('usage_category', $category)
            ->where('active', true)
            ->orderByDesc('effective_from')
            ->first();

        $unit = max(1, (int) ($rateCard->billing_unit_seconds ?? 60));
        $quantityMinutes = round($totalSeconds / $unit, 4);
        $rate = $rateCard ? (float) $rateCard->rate_per_minute : 0.0;
        $calculatedAmount = round($quantityMinutes * $rate, 4);

        $confirmedAmount = $providerReported ?? ($hasProviderCost ? round($providerSumCost, 4) : null);
        $costBasis = $confirmedAmount !== null ? 'confirmed_provider' : 'estimated';
        $rateSource = $rateCard ? 'rate_card' : ($confirmedAmount !== null ? 'provider_reported' : 'rate_card');
        $variance = $confirmedAmount !== null ? round($confirmedAmount - $calculatedAmount, 4) : null;
        $status = $variance === null ? 'pending_review' : (abs($variance) <= 0.01 ? 'matched' : 'variance_flagged');

        $id = (string) Str::ulid();
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('billing_reconciliations')->insert([
            'id' => $id,
            'organization_id' => $actor->organization_id,
            'billing_period_start' => $fromDate,
            'billing_period_end' => $toDate,
            'provider' => $provider,
            'provider_account_key' => $accountKey,
            'usage_category' => $category,
            'quantity' => number_format($quantityMinutes, 4, '.', ''),
            'rate_source' => $rateSource,
            'calculated_amount' => number_format($calculatedAmount, 4, '.', ''),
            'provider_reported_amount' => $confirmedAmount !== null ? number_format($confirmedAmount, 4, '.', '') : null,
            'variance' => $variance !== null ? number_format($variance, 4, '.', '') : null,
            'cost_basis' => $costBasis,
            'status' => $status,
            'review_notes' => $input['review_notes'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->presentBilling(DB::table('billing_reconciliations')->where('id', $id)->first());
    }

    /**
     * @return array<string, mixed>
     */
    public function listBilling(stdClass $actor): array
    {
        $rateCards = DB::table('provider_rate_cards')
            ->where('organization_id', $actor->organization_id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (stdClass $r): array => [
                'id' => $r->id,
                'provider' => $r->provider,
                'provider_account_key' => $r->provider_account_key,
                'usage_category' => $r->usage_category,
                'rate_per_minute' => (float) $r->rate_per_minute,
                'billing_unit_seconds' => (int) $r->billing_unit_seconds,
                'currency' => $r->currency,
                'effective_from' => $r->effective_from,
                'effective_to' => $r->effective_to,
                'active' => (bool) $r->active,
            ])->all();

        $reconciliations = DB::table('billing_reconciliations')
            ->where('organization_id', $actor->organization_id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map($this->presentBilling(...))
            ->all();

        return [
            'rate_cards' => $rateCards,
            'reconciliations' => $reconciliations,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function reviewBilling(stdClass $actor, string $id, array $input): array
    {
        $row = DB::table('billing_reconciliations')
            ->where('organization_id', $actor->organization_id)
            ->where('id', $id)
            ->first();
        if (! $row) {
            abort(404, 'Billing reconciliation not found.');
        }

        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('billing_reconciliations')->where('id', $id)->update([
            'status' => (string) $input['status'],
            'review_notes' => (string) $input['review_notes'],
            'reviewed_by' => $actor->id,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->presentBilling(DB::table('billing_reconciliations')->where('id', $id)->first());
    }

    /**
     * @param  \Illuminate\Support\Collection<int, stdClass>  $rateCards
     */
    private function estimateCallCost($rateCards, string $provider, string $accountKey, string $direction, int $seconds): ?string
    {
        if ($seconds <= 0) {
            return null;
        }
        $category = $direction === 'inbound' ? 'inbound_voice' : 'outbound_voice';
        $card = $rateCards->first(fn (stdClass $c): bool => $c->provider === $provider
            && $c->provider_account_key === $accountKey
            && $c->usage_category === $category);
        if (! $card) {
            return null;
        }
        $unit = max(1, (int) $card->billing_unit_seconds);
        $units = ceil($seconds / $unit);

        return number_format($units * ((float) $card->rate_per_minute * ($unit / 60)), 4, '.', '');
    }

    private function presentBilling(stdClass $r): array
    {
        return [
            'id' => $r->id,
            'billing_period_start' => $r->billing_period_start,
            'billing_period_end' => $r->billing_period_end,
            'provider' => $r->provider,
            'provider_account_key' => $r->provider_account_key,
            'usage_category' => $r->usage_category,
            'quantity' => (float) $r->quantity,
            'rate_source' => $r->rate_source,
            'calculated_amount' => (float) $r->calculated_amount,
            'provider_reported_amount' => $r->provider_reported_amount !== null ? (float) $r->provider_reported_amount : null,
            'variance' => $r->variance !== null ? (float) $r->variance : null,
            'cost_basis' => $r->cost_basis,
            'status' => $r->status,
            'review_notes' => $r->review_notes,
            'reviewed_by' => $r->reviewed_by,
            'reviewed_at' => $r->reviewed_at ? CarbonImmutable::parse($r->reviewed_at, 'UTC')->toIso8601String() : null,
            'created_at' => CarbonImmutable::parse($r->created_at, 'UTC')->toIso8601String(),
        ];
    }
}
