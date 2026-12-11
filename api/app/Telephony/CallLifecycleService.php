<?php

namespace App\Telephony;

use App\Jobs\ProcessProviderEvent;
use App\Workflow\TaskWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

final class CallLifecycleService
{
    public const STATE_RANK = [
        'requested' => 1,
        'ringing' => 2,
        'connected' => 3,
        'terminal' => 4,
    ];

    public function __construct(private TelephonyManager $telephony, private TaskWorkflow $workflow) {}

    /**
     * @return array{status: string, inbox_id: ?string, event_type: string}
     */
    public function ingestWebhook(TelephonyProvider $provider, Request $request): array
    {
        $event = $provider->normalizeWebhook($request);
        $now = CarbonImmutable::now('UTC');
        $inboxId = (string) Str::ulid();

        $envelope = json_encode([
            'normalized' => [
                'provider' => $event->provider,
                'account_key' => $event->accountKey,
                'event_key' => $event->eventKey,
                'provider_call_id' => $event->providerCallId,
                'request_id' => $event->requestId,
                'event_type' => $event->eventType,
                'normalized_state' => $event->normalizedState,
                'terminal_outcome' => $event->terminalOutcome,
                'provider_status' => $event->providerStatus,
                'occurred_at' => $event->occurredAt->toIso8601String(),
                'duration_seconds' => $event->durationSeconds,
                'customer_duration_seconds' => $event->customerDurationSeconds,
                'recording_ref' => $event->recordingRef,
                'legs' => $event->legs,
            ],
            'raw' => $event->rawPayload,
        ], JSON_THROW_ON_ERROR);

        $headers = [
            'content_type' => $request->header('Content-Type'),
            'user_agent' => Str::limit((string) $request->userAgent(), 160, ''),
        ];

        // Webhooks are unauthenticated application traffic until this point.
        // Associate an event only when it maps unambiguously to an existing
        // organization-owned call. Unmatched events remain operational evidence
        // for platform operators but are not exposed in tenant-facing inboxes.
        $organizationId = null;
        if ($event->providerCallId !== null || $event->requestId !== null) {
            $organizations = DB::table('call_sessions')
                ->where('provider', $event->provider)
                ->where('provider_account_key', $event->accountKey)
                ->where(function ($query) use ($event): void {
                    if ($event->providerCallId !== null) {
                        $query->where('provider_call_id', $event->providerCallId);
                    }
                    if ($event->requestId !== null) {
                        $query->orWhere('request_id', $event->requestId);
                    }
                })
                ->distinct()
                ->pluck('organization_id');
            $organizationId = $organizations->count() === 1 ? $organizations->first() : null;
        }

        try {
            DB::table('provider_event_inbox')->insert([
                'id' => $inboxId,
                'provider' => $event->provider,
                'provider_account_key' => $event->accountKey,
                'event_key' => $event->eventKey,
                'provider_call_id' => $event->providerCallId,
                'request_id' => $event->requestId,
                'event_type' => $event->eventType,
                'organization_id' => $organizationId,
                'payload_encrypted' => Crypt::encryptString($envelope),
                'headers_summary' => json_encode($headers, JSON_THROW_ON_ERROR),
                'processing_status' => 'pending',
                'attempts' => 0,
                'occurred_at' => $event->occurredAt->format('Y-m-d H:i:s.u'),
                'received_at' => $now->format('Y-m-d H:i:s.u'),
                'expires_at' => $now->addDays(max(1, (int) config('telephony.inbox_retention_days', 30)))->format('Y-m-d H:i:s.u'),
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = DB::table('provider_event_inbox')
                ->where('provider', $event->provider)
                ->where('provider_account_key', $event->accountKey)
                ->where('event_key', $event->eventKey)
                ->value('id');

            return [
                'status' => 'duplicate',
                'inbox_id' => $existing,
                'event_type' => $event->eventType,
            ];
        }

        ProcessProviderEvent::dispatch($inboxId)->afterCommit();

        return [
            'status' => 'accepted',
            'inbox_id' => $inboxId,
            'event_type' => $event->eventType,
        ];
    }

    public function processInboxItem(string $inboxId): string
    {
        return DB::transaction(function () use ($inboxId): string {
            $row = DB::table('provider_event_inbox')->where('id', $inboxId)->lockForUpdate()->first();
            if ($row === null) {
                return 'missing';
            }
            if (in_array($row->processing_status, ['processed', 'duplicate', 'quarantined'], true)) {
                return 'skipped';
            }

            $now = CarbonImmutable::now('UTC');
            $attempts = ((int) $row->attempts) + 1;

            try {
                $envelope = json_decode(Crypt::decryptString($row->payload_encrypted), true, flags: JSON_THROW_ON_ERROR);
                $event = $envelope['normalized'] ?? null;
                if (! is_array($event) || ! isset($event['normalized_state'])) {
                    DB::table('provider_event_inbox')->where('id', $inboxId)->update([
                        'processing_status' => 'quarantined',
                        'attempts' => $attempts,
                        'last_error' => 'Invalid normalized payload structure.',
                        'processed_at' => $now->format('Y-m-d H:i:s.u'),
                    ]);

                    return 'quarantined';
                }

                $session = $this->findSessionForEvent($row->provider, $row->provider_account_key, $event);
                if ($session === null) {
                    DB::table('provider_event_inbox')->where('id', $inboxId)->update([
                        'processing_status' => 'quarantined',
                        'attempts' => $attempts,
                        'last_error' => 'No matching call session for provider event.',
                        'processed_at' => $now->format('Y-m-d H:i:s.u'),
                    ]);

                    return 'quarantined';
                }

                $this->applyNormalizedEvent($session, $event);

                DB::table('provider_event_inbox')->where('id', $inboxId)->update([
                    'processing_status' => 'processed',
                    'attempts' => $attempts,
                    'last_error' => null,
                    'processed_at' => $now->format('Y-m-d H:i:s.u'),
                ]);

                return 'processed';
            } catch (Throwable $exception) {
                DB::table('provider_event_inbox')->where('id', $inboxId)->update([
                    'processing_status' => 'failed',
                    'attempts' => $attempts,
                    'last_error' => Str::limit($exception->getMessage(), 450, ''),
                ]);

                throw $exception;
            }
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    public function applyNormalizedEvent(stdClass $session, array $event): void
    {
        $now = CarbonImmutable::now('UTC');
        $occurredAt = isset($event['occurred_at'])
            ? CarbonImmutable::parse((string) $event['occurred_at'], 'UTC')
            : $now;

        $currentState = $session->state;
        $incomingState = (string) ($event['normalized_state'] ?? 'requested');
        $currentRank = self::STATE_RANK[$currentState] ?? 1;
        $incomingRank = self::STATE_RANK[$incomingState] ?? 1;
        $advancing = $incomingRank > $currentRank;
        $nextState = $advancing ? $incomingState : $currentState;

        $updates = [
            'state' => $nextState,
            'last_event_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ];

        if ($advancing && isset($event['provider_status'])) {
            $updates['provider_status'] = (string) $event['provider_status'];
        }
        if ($session->provider_call_id === null && ! empty($event['provider_call_id'])) {
            $updates['provider_call_id'] = (string) $event['provider_call_id'];
        }

        if ($incomingRank >= 2 && $session->ringing_at === null) {
            $updates['ringing_at'] = $occurredAt->format('Y-m-d H:i:s.u');
        }
        if ($incomingRank >= 3 && $session->connected_at === null) {
            $updates['connected_at'] = $occurredAt->format('Y-m-d H:i:s.u');
        }

        $enteringTerminal = $currentState !== 'terminal' && $nextState === 'terminal';
        if ($enteringTerminal) {
            $updates['ended_at'] = $occurredAt->format('Y-m-d H:i:s.u');
            $updates['terminal_outcome'] = $event['terminal_outcome'] ?? 'completed';
        }

        if (isset($event['duration_seconds']) && $event['duration_seconds'] !== null) {
            $duration = max(0, (int) $event['duration_seconds']);
            if ($session->duration_seconds === null || $duration > (int) $session->duration_seconds) {
                $updates['duration_seconds'] = $duration;
            }
        }
        if (isset($event['customer_duration_seconds']) && $event['customer_duration_seconds'] !== null) {
            $customerDuration = max(0, (int) $event['customer_duration_seconds']);
            if ($session->customer_duration_seconds === null || $customerDuration > (int) $session->customer_duration_seconds) {
                $updates['customer_duration_seconds'] = $customerDuration;
            }
        }

        DB::table('call_sessions')->where('id', $session->id)->update($updates);

        $this->projectLegs($session, $event, $nextState, $occurredAt);

        if (! empty($event['recording_ref'])) {
            $this->upsertRecordingRef($session, (string) $event['recording_ref'], $now);
        }

        if ($enteringTerminal) {
            $outcome = (string) ($updates['terminal_outcome'] ?? 'completed');
            $this->finalizeTerminalSession($session, $outcome, $now);
        }
    }

    /**
     * @return array{checked: int, reconciled: int, uncertain: int}
     */
    public function reconcileStaleCalls(int $limit = 50): array
    {
        $cutoff = CarbonImmutable::now('UTC')
            ->subMinutes(max(1, (int) config('telephony.stale_minutes', 3)))
            ->format('Y-m-d H:i:s.u');

        $candidates = DB::table('call_sessions')
            ->where('state', '!=', 'terminal')
            ->where(function ($query) use ($cutoff): void {
                $query->where('last_event_at', '<=', $cutoff)
                    ->orWhere(function ($nested) use ($cutoff): void {
                        $nested->whereNull('last_event_at')->where('requested_at', '<=', $cutoff);
                    });
            })
            ->orderBy('requested_at')
            ->limit($limit)
            ->get();

        $checked = 0;
        $reconciled = 0;
        $uncertain = 0;

        foreach ($candidates as $candidate) {
            $checked++;
            $provider = $this->telephony->driver($candidate->provider);
            $snapshot = $candidate->provider_call_id !== null
                ? $provider->fetchCallDetails($candidate->provider_call_id, $candidate->request_id)
                : null;

            $outcome = DB::transaction(function () use ($candidate, $snapshot): string {
                $locked = DB::table('call_sessions')->where('id', $candidate->id)->lockForUpdate()->first();
                if ($locked === null || $locked->state === 'terminal') {
                    return 'skipped';
                }

                $attempts = ((int) $locked->reconcile_attempts) + 1;
                DB::table('call_sessions')->where('id', $locked->id)->update(['reconcile_attempts' => $attempts]);

                if ($snapshot !== null) {
                    $this->applyNormalizedEvent($locked, $this->snapshotToEvent($snapshot));

                    return 'reconciled';
                }

                $maxAttempts = max(1, (int) config('telephony.max_reconcile_attempts', 5));
                if ($attempts >= $maxAttempts) {
                    $now = CarbonImmutable::now('UTC');
                    $this->applyNormalizedEvent($locked, [
                        'normalized_state' => 'terminal',
                        'terminal_outcome' => 'uncertain',
                        'provider_status' => 'reconciliation_timeout',
                        'occurred_at' => $now->toIso8601String(),
                    ]);

                    return 'uncertain';
                }

                return 'pending';
            }, 3);

            if ($outcome === 'reconciled') {
                $reconciled++;
            } elseif ($outcome === 'uncertain') {
                $uncertain++;
            }
        }

        return ['checked' => $checked, 'reconciled' => $reconciled, 'uncertain' => $uncertain];
    }

    public function syncActiveCall(stdClass $session): bool
    {
        if ($session->state === 'terminal' || $session->provider_call_id === null || $session->provider_call_id === '') {
            return false;
        }

        try {
            $provider = $this->telephony->driver($session->provider);
            $snapshot = $provider->fetchCallDetails((string) $session->provider_call_id, $session->request_id);
        } catch (Throwable) {
            return false;
        }

        if ($snapshot === null) {
            return false;
        }

        $event = $this->snapshotToEvent($snapshot);

        return DB::transaction(function () use ($session, $event): bool {
            $locked = DB::table('call_sessions')->where('id', $session->id)->lockForUpdate()->first();
            if ($locked === null || $locked->state === 'terminal') {
                return false;
            }

            $this->applyNormalizedEvent($locked, $event);

            return true;
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotToEvent(NormalizedProviderEvent $snapshot): array
    {
        return [
            'provider' => $snapshot->provider,
            'account_key' => $snapshot->accountKey,
            'event_key' => $snapshot->eventKey,
            'provider_call_id' => $snapshot->providerCallId,
            'request_id' => $snapshot->requestId,
            'event_type' => $snapshot->eventType,
            'normalized_state' => $snapshot->normalizedState,
            'terminal_outcome' => $snapshot->terminalOutcome,
            'provider_status' => $snapshot->providerStatus,
            'occurred_at' => $snapshot->occurredAt->toIso8601String(),
            'duration_seconds' => $snapshot->durationSeconds,
            'customer_duration_seconds' => $snapshot->customerDurationSeconds,
            'recording_ref' => $snapshot->recordingRef,
            'legs' => $snapshot->legs,
        ];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function findSessionForEvent(string $provider, string $accountKey, array $event): ?stdClass
    {
        if (! empty($event['provider_call_id'])) {
            $session = DB::table('call_sessions')
                ->where('provider', $provider)
                ->where('provider_account_key', $accountKey)
                ->where('provider_call_id', (string) $event['provider_call_id'])
                ->lockForUpdate()
                ->first();
            if ($session !== null) {
                return $session;
            }
        }

        if (! empty($event['request_id'])) {
            return DB::table('call_sessions')
                ->where('request_id', (string) $event['request_id'])
                ->lockForUpdate()
                ->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function projectLegs(stdClass $session, array $event, string $sessionState, CarbonImmutable $occurredAt): void
    {
        $legs = is_array($event['legs'] ?? null) ? $event['legs'] : [];
        if ($legs !== []) {
            foreach ($legs as $index => $leg) {
                if (! is_array($leg) || empty($leg['provider_leg_id'])) {
                    continue;
                }
                $legId = (string) $leg['provider_leg_id'];
                $legState = (string) ($leg['state'] ?? $sessionState);
                $existing = DB::table('call_legs')
                    ->where('call_session_id', $session->id)
                    ->where('provider_leg_id', $legId)
                    ->lockForUpdate()
                    ->first();

                if ($existing === null) {
                    DB::table('call_legs')->insert([
                        'id' => (string) Str::ulid(),
                        'call_session_id' => $session->id,
                        'provider_leg_id' => $legId,
                        'role' => (string) ($leg['role'] ?? 'transfer_target'),
                        'branch_id' => $leg['branch_id'] ?? $session->branch_id,
                        'team_id' => $leg['team_id'] ?? $session->team_id,
                        'employee_id' => $leg['employee_id'] ?? null,
                        'endpoint_masked' => $leg['endpoint_masked'] ?? null,
                        'transfer_order' => (int) ($leg['transfer_order'] ?? ($index + 1)),
                        'state' => $legState,
                        'terminal_outcome' => $leg['terminal_outcome'] ?? ($legState === 'terminal' ? ($event['terminal_outcome'] ?? 'completed') : null),
                        'disposition_candidate' => (bool) ($leg['disposition_candidate'] ?? false),
                        'started_at' => $occurredAt->format('Y-m-d H:i:s.u'),
                        'ringing_at' => (self::STATE_RANK[$legState] ?? 1) >= 2 ? $occurredAt->format('Y-m-d H:i:s.u') : null,
                        'connected_at' => (self::STATE_RANK[$legState] ?? 1) >= 3 ? $occurredAt->format('Y-m-d H:i:s.u') : null,
                        'ended_at' => $legState === 'terminal' ? $occurredAt->format('Y-m-d H:i:s.u') : null,
                        'duration_seconds' => isset($leg['duration_seconds']) ? (int) $leg['duration_seconds'] : null,
                    ]);
                } else {
                    $existingRank = self::STATE_RANK[$existing->state] ?? 1;
                    $incomingRank = self::STATE_RANK[$legState] ?? 1;
                    if ($incomingRank > $existingRank) {
                        $update = ['state' => $legState];
                        if ($incomingRank >= 2 && $existing->ringing_at === null) {
                            $update['ringing_at'] = $occurredAt->format('Y-m-d H:i:s.u');
                        }
                        if ($incomingRank >= 3 && $existing->connected_at === null) {
                            $update['connected_at'] = $occurredAt->format('Y-m-d H:i:s.u');
                        }
                        if ($legState === 'terminal') {
                            $update['ended_at'] = $occurredAt->format('Y-m-d H:i:s.u');
                            $update['terminal_outcome'] = $leg['terminal_outcome'] ?? $event['terminal_outcome'] ?? 'completed';
                        }
                        if (isset($leg['duration_seconds'])) {
                            $update['duration_seconds'] = (int) $leg['duration_seconds'];
                        }
                        DB::table('call_legs')->where('id', $existing->id)->update($update);
                    }
                }
            }

            return;
        }

        $defaultLegs = DB::table('call_legs')
            ->where('call_session_id', $session->id)
            ->lockForUpdate()
            ->get();

        $targetRank = self::STATE_RANK[$sessionState] ?? 1;
        foreach ($defaultLegs as $leg) {
            $legRank = self::STATE_RANK[$leg->state] ?? 1;
            if ($targetRank <= $legRank) {
                continue;
            }
            $update = ['state' => $sessionState];
            if ($targetRank >= 2 && $leg->ringing_at === null) {
                $update['ringing_at'] = $occurredAt->format('Y-m-d H:i:s.u');
            }
            if ($targetRank >= 3 && $leg->connected_at === null) {
                $update['connected_at'] = $occurredAt->format('Y-m-d H:i:s.u');
            }
            if ($sessionState === 'terminal') {
                $update['ended_at'] = $occurredAt->format('Y-m-d H:i:s.u');
                $update['terminal_outcome'] = $event['terminal_outcome'] ?? 'completed';
                if (isset($event['duration_seconds']) && $event['duration_seconds'] !== null) {
                    $update['duration_seconds'] = max(0, (int) $event['duration_seconds']);
                }
            }
            DB::table('call_legs')->where('id', $leg->id)->update($update);
        }
    }

    private function upsertRecordingRef(stdClass $session, string $recordingRef, CarbonImmutable $now): void
    {
        $existing = DB::table('call_recordings')->where('call_session_id', $session->id)->lockForUpdate()->first();
        $encryptedRef = Crypt::encryptString($recordingRef);
        if ($existing === null) {
            DB::table('call_recordings')->insert([
                'id' => (string) Str::ulid(),
                'call_session_id' => $session->id,
                'organization_id' => $session->organization_id,
                'branch_id' => $session->branch_id,
                'provider_recording_ref' => $encryptedRef,
                'notice_played' => (bool) $session->recording_eligible,
                'eligibility_status' => $session->recording_eligible ? 'pending' : 'skipped',
                'created_at' => $now->format('Y-m-d H:i:s.u'),
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        } else {
            DB::table('call_recordings')->where('id', $existing->id)->update([
                'provider_recording_ref' => $encryptedRef,
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        }
    }

    private function finalizeTerminalSession(stdClass $session, string $outcome, CarbonImmutable $now): void
    {
        $accountableEmployeeId = DB::table('call_legs')
            ->where('call_session_id', $session->id)
            ->where('disposition_candidate', true)
            ->where('state', 'connected')
            ->orderByDesc('transfer_order')
            ->value('employee_id') ?? $session->employee_id;

        DB::table('call_dispositions')->insertOrIgnore([
            'id' => (string) Str::ulid(),
            'call_session_id' => $session->id,
            'organization_id' => $session->organization_id,
            'branch_id' => $session->branch_id,
            'team_id' => $session->team_id,
            'accountable_employee_id' => $accountableEmployeeId,
            'status' => $accountableEmployeeId !== null ? 'pending' : 'supervisor_queue',
            'technical_outcome' => $outcome,
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);

        DB::table('call_admissions')
            ->where('call_session_id', $session->id)
            ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
            ->update([
                'status' => 'released',
                'released_at' => $now->format('Y-m-d H:i:s.u'),
            ]);

        if ($session->direction === 'inbound' && $outcome === 'missed') {
            [$dueAt, $slaAt] = $this->workflow->deadlines(
                $session->organization_id, $session->branch_id, 'missed_call_callback', $now
            );
            DB::table('tasks')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'organization_id' => $session->organization_id,
                'branch_id' => $session->branch_id,
                'team_id' => $session->team_id,
                'assigned_employee_id' => $session->employee_id,
                'lead_id' => $session->lead_id,
                'contact_id' => $session->contact_id,
                'call_session_id' => $session->id,
                'kind' => 'missed_call_callback',
                'dedupe_key' => 'missed:'.$session->id,
                'title' => 'Missed call callback',
                'status' => 'open',
                'due_at' => $dueAt->format('Y-m-d H:i:s.u'),
                'sla_due_at' => $slaAt?->format('Y-m-d H:i:s.u'),
                'created_at' => $now->format('Y-m-d H:i:s.u'),
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        }
    }
}
