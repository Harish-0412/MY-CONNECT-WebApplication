<?php

namespace App\Telephony;

use App\Crm\ContactPhones;
use App\Identity\PrivilegedAudit;
use App\Identity\WorkforceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class CallService
{
    public function __construct(
        private WorkforceAccess $access,
        private ContactPhones $phones,
        private TelephonyManager $telephony,
        private CallLifecycleService $lifecycle,
        private CallAdmissionPolicy $admission,
        private PrivilegedAudit $audit,
        private TelephonySettingsService $settings,
        private AvailabilityService $availability,
    ) {}

    public function list(stdClass $actor, array $input): array
    {
        $this->access->authorize($actor, 'telephony.read');

        $query = $this->scopedSessions($actor)
            ->when(isset($input['state']), fn ($q) => $q->where('call_sessions.state', $input['state']))
            ->when(isset($input['direction']), fn ($q) => $q->where('call_sessions.direction', $input['direction']))
            ->orderByDesc('call_sessions.requested_at')
            ->orderByDesc('call_sessions.id');

        /** @var LengthAwarePaginator $page */
        $page = $query->paginate(25, [
            'call_sessions.*',
            'branches.name as branch_name',
            'teams.name as team_name',
            'users.name as employee_name',
            'crm_leads.title as lead_title',
            'crm_contacts.name as contact_name',
            'call_dispositions.id as disposition_id',
            'call_dispositions.status as disposition_status',
            'call_dispositions.technical_outcome as disposition_technical_outcome',
        ]);

        $pendingDispositions = DB::table('call_dispositions')
            ->where('organization_id', $actor->organization_id)
            ->where('accountable_employee_id', $actor->id)
            ->where('status', 'pending')
            ->count();

        $activeCallId = DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->where('employee_id', $actor->id)
            ->where('state', '!=', 'terminal')
            ->value('id');

        return [
            'data' => collect($page->items())->map($this->presentSession(...))->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'active_call_id' => $activeCallId,
                'pending_dispositions' => $pendingDispositions,
            ],
        ];
    }

    public function show(stdClass $actor, string $id): array
    {
        $this->access->authorize($actor, 'telephony.read');

        $session = $this->findScopedSession($actor, $id);
        if (
            $session->state !== 'terminal'
            && $session->provider_call_id !== null
            && (
                $session->last_event_at === null
                || CarbonImmutable::parse($session->last_event_at, 'UTC')->lte(CarbonImmutable::now('UTC')->subSeconds(3))
            )
            && $this->lifecycle->syncActiveCall($session)
        ) {
            $session = $this->findScopedSession($actor, $id);
        }

        $legs = DB::table('call_legs')
            ->leftJoin('employees', 'employees.id', '=', 'call_legs.employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->where('call_legs.call_session_id', $session->id)
            ->orderBy('call_legs.transfer_order')
            ->orderBy('call_legs.id')
            ->get([
                'call_legs.*',
                'users.name as employee_name',
            ])
            ->map($this->presentLeg(...))
            ->all();

        return $this->presentSession($session) + ['legs' => $legs];
    }

    /**
     * @param  array{request_id: string, lead_id?: ?string, destination?: ?string, country?: ?string, purpose?: ?string}  $input
     */
    public function initiate(stdClass $actor, array $input): array
    {
        $this->access->authorize($actor, 'telephony.call');
        $orgSettings = $this->settings->resolvedForOrganization($actor->organization_id);
        $provider = $this->telephony->driver($orgSettings['provider']);

        $existing = DB::table('call_sessions')
            ->where('organization_id', $actor->organization_id)
            ->where('request_id', $input['request_id'])
            ->first();

        if ($existing !== null) {
            return ['replayed' => true, 'call' => $this->show($actor, $existing->id)];
        }

        $reservation = DB::transaction(function () use ($actor, $input, $provider, $orgSettings): array {
            $employee = DB::table('employees')->where('id', $actor->id)->lockForUpdate()->first();
            abort_unless($employee && $employee->active, 403);

            if ($employee->endpoint === null) {
                throw ValidationException::withMessages([
                    'endpoint' => 'Configure an approved call endpoint for your profile before placing calls.',
                ]);
            }

            $fromEndpoint = Crypt::decryptString($employee->endpoint);
            if ($this->admission->isPublicNumber($fromEndpoint, $actor->organization_id)) {
                throw ValidationException::withMessages([
                    'endpoint' => 'Your calling endpoint matches the company ExoPhone caller ID. Update My call endpoint to your personal mobile number.',
                ]);
            }
            $now = CarbonImmutable::now('UTC');
            $timezone = DB::table('organizations')->where('id', $actor->organization_id)->value('timezone') ?: 'UTC';
            $localDay = $now->setTimezone($timezone)->format('Y-m-d');

            $leadId = $input['lead_id'] ?? null;
            $purpose = (string) ($input['purpose'] ?? ($leadId !== null ? 'lead_follow_up' : 'manual'));
            $contactId = null;
            $phoneIndexId = null;
            $branchId = $actor->branch_id;
            $teamId = $actor->team_id;
            $destination = null;

            $this->admission->assertContactWindow($timezone, $now, $purpose, $orgSettings);

            if ($leadId !== null) {
                $lead = $this->access->leads($actor)
                    ->where('crm_leads.id', $leadId)
                    ->lockForUpdate()
                    ->first([
                        'crm_leads.id',
                        'crm_leads.team_id',
                        'crm_contacts.id as contact_id',
                        'crm_contacts.branch_id',
                        'crm_contacts.phone_index_id',
                        'crm_contacts.encrypted_phone',
                        'crm_contacts.erased_at',
                    ]);
                abort_unless($lead !== null, 404);
                if ($lead->erased_at !== null) {
                    throw ValidationException::withMessages([
                        'lead_id' => 'This contact has been erased and cannot be called.',
                    ]);
                }

                $contactId = $lead->contact_id;
                $phoneIndexId = $lead->phone_index_id;
                $branchId = $lead->branch_id;
                $teamId = $lead->team_id ?? $teamId;
                $destination = Crypt::decryptString($lead->encrypted_phone);
            } else {
                $this->access->authorize($actor, 'telephony.manual_dial');
                if (! $orgSettings['allow_manual_dial']) {
                    abort(403, 'Manual dialling is disabled for this workspace.');
                }
                $rawPhone = (string) ($input['destination'] ?? '');
                $country = strtoupper((string) ($input['country'] ?? config('telephony.default_country', 'IN')));
                $destination = $this->phones->normalize($rawPhone, $country);
                $phoneIndexId = $this->phones->lookup($actor->organization_id, $destination);
            }

            if ($this->admission->isPublicNumber($destination, $actor->organization_id)) {
                throw ValidationException::withMessages([
                    'destination' => 'Enter the recipient mobile number — not the company ExoPhone caller ID.',
                ]);
            }
            if ($this->sameLastTenDigits($fromEndpoint, $destination)) {
                throw ValidationException::withMessages([
                    'destination' => 'Recipient phone number cannot match your own call endpoint.',
                ]);
            }
            $this->admission->assertDestinationAllowed($destination);
            $this->admission->assertContactPolicy($actor->organization_id, $destination, $contactId, $purpose, $now);
            $this->admission->assertCapacityAndLimits($actor, $leadId, $phoneIndexId, $branchId, $localDay, $now, $orgSettings);

            if ($leadId === null && $branchId !== null) {
                [$leadId, $contactId, $phoneIndexId] = $this->resolveManualLead(
                    $actor,
                    $branchId,
                    $teamId,
                    $destination,
                    $phoneIndexId,
                    $input['request_id'],
                    $now,
                );
            }

            $callerId = $orgSettings['outgoing_number'] ?? $provider->defaultCallerId();
            if ($callerId === null) {
                throw ValidationException::withMessages([
                    'provider' => 'Configure at least one approved public caller identity for the active telephony provider.',
                ]);
            }

            $sessionId = (string) Str::ulid();
            $masked = $this->maskPhone($destination);

            DB::table('call_sessions')->insert([
                'id' => $sessionId,
                'organization_id' => $actor->organization_id,
                'branch_id' => $branchId,
                'team_id' => $teamId,
                'employee_id' => $actor->id,
                'lead_id' => $leadId,
                'contact_id' => $contactId,
                'phone_index_id' => $phoneIndexId,
                'direction' => 'outbound',
                'purpose' => $purpose,
                'provider' => $provider->providerKey(),
                'provider_account_key' => $provider->accountKey(),
                'provider_call_id' => null,
                'request_id' => $input['request_id'],
                'public_identity' => $callerId,
                'destination_masked' => $masked,
                'encrypted_destination' => Crypt::encryptString($destination),
                'state' => 'requested',
                'terminal_outcome' => null,
                'provider_status' => 'requested',
                'requested_at' => $now->format('Y-m-d H:i:s.u'),
                'last_event_at' => $now->format('Y-m-d H:i:s.u'),
                'recording_eligible' => false,
                'created_at' => $now->format('Y-m-d H:i:s.u'),
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);

            DB::table('call_legs')->insert([
                [
                    'id' => (string) Str::ulid(),
                    'call_session_id' => $sessionId,
                    'provider_leg_id' => null,
                    'role' => 'employee',
                    'branch_id' => $branchId,
                    'team_id' => $teamId,
                    'employee_id' => $actor->id,
                    'endpoint_masked' => $this->maskPhone($fromEndpoint),
                    'transfer_order' => 0,
                    'state' => 'requested',
                    'terminal_outcome' => null,
                    'disposition_candidate' => true,
                    'started_at' => $now->format('Y-m-d H:i:s.u'),
                ],
                [
                    'id' => (string) Str::ulid(),
                    'call_session_id' => $sessionId,
                    'provider_leg_id' => null,
                    'role' => 'customer',
                    'branch_id' => $branchId,
                    'team_id' => null,
                    'employee_id' => null,
                    'endpoint_masked' => $masked,
                    'transfer_order' => 1,
                    'state' => 'requested',
                    'terminal_outcome' => null,
                    'disposition_candidate' => false,
                    'started_at' => $now->format('Y-m-d H:i:s.u'),
                ],
            ]);

            $admissionId = (string) Str::ulid();
            DB::table('call_admissions')->insert([
                'id' => $admissionId,
                'organization_id' => $actor->organization_id,
                'branch_id' => $branchId,
                'employee_id' => $actor->id,
                'lead_id' => $leadId,
                'phone_index_id' => $phoneIndexId,
                'call_session_id' => $sessionId,
                'request_id' => $input['request_id'],
                'status' => 'reserved',
                'local_day' => $localDay,
                'reserved_at' => $now->format('Y-m-d H:i:s.u'),
            ]);

            return [
                'session_id' => $sessionId,
                'admission_id' => $admissionId,
                'from' => $fromEndpoint,
                'to' => $destination,
                'caller_id' => $callerId,
            ];
        }, 3);

        $dispatch = $provider->initiateCall([
            'from' => $reservation['from'],
            'to' => $reservation['to'],
            'caller_id' => $reservation['caller_id'],
            'request_id' => $input['request_id'],
            'record' => false,
            'custom_field' => $input['request_id'],
            'exotel_settings' => $orgSettings['exotel'] ?? null,
        ]);

        $this->availability->invalidateRoutingSnapshot($actor->organization_id);

        DB::transaction(function () use ($reservation, $dispatch): void {
            $now = CarbonImmutable::now('UTC');
            $session = DB::table('call_sessions')->where('id', $reservation['session_id'])->lockForUpdate()->first();
            if ($session === null) {
                return;
            }

            if ($dispatch->status === 'accepted') {
                DB::table('call_sessions')->where('id', $session->id)->update([
                    'provider_call_id' => $dispatch->providerCallId,
                    'provider_status' => $dispatch->providerStatus,
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
                DB::table('call_admissions')->where('id', $reservation['admission_id'])->update([
                    'status' => 'dispatched',
                ]);
            } elseif ($dispatch->status === 'uncertain') {
                DB::table('call_sessions')->where('id', $session->id)->update([
                    'provider_call_id' => $dispatch->providerCallId,
                    'provider_status' => $dispatch->providerStatus,
                    'metadata' => json_encode(['dispatch_error' => $dispatch->errorMessage], JSON_THROW_ON_ERROR),
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
                DB::table('call_admissions')->where('id', $reservation['admission_id'])->update([
                    'status' => 'uncertain',
                    'rejection_code' => $dispatch->providerStatus,
                ]);
            } else {
                DB::table('call_sessions')->where('id', $session->id)->update([
                    'state' => 'terminal',
                    'terminal_outcome' => 'failed',
                    'provider_status' => $dispatch->providerStatus ?? 'rejected',
                    'ended_at' => $now->format('Y-m-d H:i:s.u'),
                    'metadata' => json_encode(['dispatch_error' => $dispatch->errorMessage], JSON_THROW_ON_ERROR),
                    'updated_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
                DB::table('call_legs')->where('call_session_id', $session->id)->update([
                    'state' => 'terminal',
                    'terminal_outcome' => 'failed',
                    'ended_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
                DB::table('call_admissions')->where('id', $reservation['admission_id'])->update([
                    'status' => 'rejected',
                    'rejection_code' => $dispatch->providerStatus ?? 'rejected',
                    'released_at' => $now->format('Y-m-d H:i:s.u'),
                ]);
            }
        }, 3);

        return ['replayed' => false, 'call' => $this->show($actor, $reservation['session_id'])];
    }

    /**
     * @param  array{type: string, event_id?: ?string, terminal_outcome?: ?string, duration_seconds?: ?int}  $input
     */
    public function simulateEvent(stdClass $actor, string $callId, array $input): array
    {
        $this->access->authorize($actor, 'telephony.read');

        $session = $this->scopedSessions($actor)->where('call_sessions.id', $callId)->firstOrFail(['call_sessions.*']);
        abort_unless($session->provider === 'fake' || $this->telephony->simulationAllowed(), 403, 'Simulated events are unavailable with the active provider.');
        $provider = $this->telephony->driver($session->provider);

        $syntheticRequest = Request::create('/api/v1/telephony/webhooks/'.$session->provider, 'POST', [
            'event_id' => $input['event_id'] ?? ('sim-'.Str::ulid()),
            'call_id' => $session->provider_call_id,
            'request_id' => $session->request_id,
            'type' => $input['type'],
            'terminal_outcome' => $input['terminal_outcome'] ?? null,
            'duration_seconds' => $input['duration_seconds'] ?? null,
            'occurred_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        ]);

        $ingest = $this->lifecycle->ingestWebhook($provider, $syntheticRequest);

        return [
            'ingest' => $ingest,
            'call' => $this->show($actor, $session->id),
        ];
    }

    public function admissionContext(stdClass $actor): array
    {
        $this->access->authorize($actor, 'telephony.read');
        $orgSettings = $this->settings->resolvedForOrganization($actor->organization_id);
        $callerId = $orgSettings['outgoing_number'] ?? $this->telephony->driver($orgSettings['provider'])->defaultCallerId();

        return $this->admission->context($actor, $this->access->permissions($actor)) + [
            'public_caller_id' => $callerId,
        ];
    }

    /**
     * @param  array{endpoint: string, country?: ?string}  $input
     */
    public function updateEndpoint(stdClass $actor, array $input): array
    {
        $this->access->authorize($actor, 'telephony.call');

        $country = strtoupper((string) ($input['country'] ?? config('telephony.default_country', 'IN')));
        $normalized = $this->phones->normalize($input['endpoint'], $country);
        if ($this->admission->isPublicNumber($normalized, $actor->organization_id)) {
            throw ValidationException::withMessages([
                'endpoint' => 'Enter your personal mobile or SIP number, not the company ExoPhone caller ID.',
            ]);
        }
        $this->admission->assertDestinationAllowed($normalized);

        $freshActor = DB::transaction(function () use ($actor, $normalized): stdClass {
            $employee = DB::table('employees')->where('id', $actor->id)->lockForUpdate()->first();
            abort_unless($employee && $employee->active, 403);

            DB::table('employees')->where('id', $employee->id)->update([
                'endpoint' => Crypt::encryptString($normalized),
                'revision' => ((int) $employee->revision) + 1,
            ]);

            $this->audit->record($employee, $employee, 'employee.endpoint_changed', 'Self-service calling endpoint configured');

            return DB::table('employees')->where('id', $employee->id)->first();
        }, 3);

        $this->availability->invalidateRoutingSnapshot($actor->organization_id);

        return $this->admissionContext($freshActor);
    }

    public function abort(stdClass $actor, string $id): array
    {
        $this->access->authorize($actor, 'telephony.read');

        DB::transaction(function () use ($actor, $id): void {
            $session = $this->scopedSessions($actor)
                ->where('call_sessions.id', $id)
                ->lockForUpdate()
                ->first(['call_sessions.*']);
            abort_unless($session !== null, 404);

            if ($session->state === 'terminal') {
                return;
            }

            abort_if(
                $session->state === 'connected',
                409,
                'Connected calls cannot be aborted; hang up and save a disposition instead.',
            );

            $now = CarbonImmutable::now('UTC');
            $nowFormatted = $now->format('Y-m-d H:i:s.u');

            DB::table('call_sessions')->where('id', $session->id)->update([
                'state' => 'terminal',
                'terminal_outcome' => 'cancelled',
                'provider_status' => 'aborted_by_user',
                'ended_at' => $nowFormatted,
                'updated_at' => $nowFormatted,
            ]);

            DB::table('call_legs')
                ->where('call_session_id', $session->id)
                ->where('state', '!=', 'terminal')
                ->update([
                    'state' => 'terminal',
                    'terminal_outcome' => 'cancelled',
                    'ended_at' => $nowFormatted,
                ]);

            DB::table('call_admissions')
                ->where('call_session_id', $session->id)
                ->whereIn('status', ['reserved', 'dispatched', 'uncertain'])
                ->update([
                    'status' => 'released',
                    'released_at' => $nowFormatted,
                ]);

            // Only leave no blocking disposition when a call never connected.
            DB::table('call_dispositions')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'call_session_id' => $session->id,
                'organization_id' => $session->organization_id,
                'branch_id' => $session->branch_id,
                'team_id' => $session->team_id,
                'accountable_employee_id' => $session->employee_id,
                'resolved_by_employee_id' => $actor->id,
                'status' => 'completed',
                'technical_outcome' => 'cancelled',
                'outcome_label' => 'Aborted before connect',
                'is_one_tap' => true,
                'resolved_at' => $nowFormatted,
                'created_at' => $nowFormatted,
                'updated_at' => $nowFormatted,
            ]);
        }, 3);

        $this->availability->invalidateRoutingSnapshot($actor->organization_id);

        return $this->show($actor, $id);
    }

    public function delete(stdClass $actor, string $id): void
    {
        $this->access->authorize($actor, 'telephony.read');

        DB::transaction(function () use ($actor, $id): void {
            $session = $this->scopedSessions($actor)
                ->where('call_sessions.id', $id)
                ->lockForUpdate()
                ->first(['call_sessions.*']);
            abort_unless($session !== null, 404);

            abort_if(
                $session->provider_call_id !== null,
                409,
                'Calls accepted by the telephony provider cannot be deleted; abort or complete them instead.',
            );

            DB::table('call_dispositions')->where('call_session_id', $session->id)->delete();
            DB::table('call_admissions')->where('call_session_id', $session->id)->delete();
            DB::table('call_legs')->where('call_session_id', $session->id)->delete();
            DB::table('call_sessions')->where('id', $session->id)->delete();
        }, 3);
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function resolveManualLead(
        stdClass $actor,
        string $branchId,
        ?string $teamId,
        string $destination,
        ?string $phoneIndexId,
        string $requestId,
        CarbonImmutable $now,
    ): array {
        if ($phoneIndexId !== null) {
            $matches = DB::table('crm_contacts')
                ->where('branch_id', $branchId)
                ->where('phone_index_id', $phoneIndexId)
                ->whereNull('erased_at')
                ->get(['id']);

            if ($matches->count() > 1) {
                return [null, null, $phoneIndexId];
            }

            if ($matches->count() === 1) {
                $contactId = $matches->first()->id;
                $existingLeadId = $this->access->leads($actor)
                    ->where('crm_leads.contact_id', $contactId)
                    ->orderByDesc('crm_leads.created_at')
                    ->value('crm_leads.id');

                if ($existingLeadId !== null) {
                    return [$existingLeadId, $contactId, $phoneIndexId];
                }

                $newLeadId = (string) Str::ulid();
                $actorName = DB::table('users')->where('id', $actor->user_id)->value('name') ?? 'Employee';
                DB::table('crm_leads')->insert([
                    'id' => $newLeadId,
                    'contact_id' => $contactId,
                    'team_id' => $teamId,
                    'owner_id' => $actor->id,
                    'owner_name' => $actorName,
                    'created_by' => $actor->id,
                    'request_id' => $requestId,
                    'title' => 'Manual dial enquiry',
                    'created_at' => $now->format('Y-m-d H:i:s.u'),
                ]);

                return [$newLeadId, $contactId, $phoneIndexId];
            }
        }

        $storage = $this->phones->storage($actor->organization_id, $destination);
        $contactId = (string) Str::ulid();
        DB::table('crm_contacts')->insert([
            'id' => $contactId,
            'branch_id' => $branchId,
            'phone_index_id' => $storage['phone_index_id'],
            'encrypted_phone' => $storage['encrypted_phone'],
            'name' => 'Manual dial '.$this->maskPhone($destination),
        ]);

        $newLeadId = (string) Str::ulid();
        $actorName = DB::table('users')->where('id', $actor->user_id)->value('name') ?? 'Employee';
        DB::table('crm_leads')->insert([
            'id' => $newLeadId,
            'contact_id' => $contactId,
            'team_id' => $teamId,
            'owner_id' => $actor->id,
            'owner_name' => $actorName,
            'created_by' => $actor->id,
            'request_id' => $requestId,
            'title' => 'Manual dial enquiry',
            'created_at' => $now->format('Y-m-d H:i:s.u'),
        ]);

        return [$newLeadId, $contactId, $storage['phone_index_id']];
    }

    public function inbox(stdClass $actor): array
    {
        $this->access->authorize($actor, 'governance.manage');

        $page = DB::table('provider_event_inbox')
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->paginate(25, [
                'id',
                'provider',
                'provider_account_key',
                'event_key',
                'provider_call_id',
                'request_id',
                'event_type',
                'processing_status',
                'attempts',
                'last_error',
                'occurred_at',
                'received_at',
                'processed_at',
            ]);

        return [
            'data' => collect($page->items())->map(fn (stdClass $row): array => [
                'id' => $row->id,
                'provider' => $row->provider,
                'event_key' => $row->event_key,
                'provider_call_id' => $row->provider_call_id,
                'request_id' => $row->request_id,
                'event_type' => $row->event_type,
                'processing_status' => $row->processing_status,
                'attempts' => (int) $row->attempts,
                'last_error' => $row->last_error,
                'occurred_at' => $row->occurred_at === null ? null : Carbon::parse($row->occurred_at, 'UTC')->toISOString(),
                'received_at' => Carbon::parse($row->received_at, 'UTC')->toISOString(),
                'processed_at' => $row->processed_at === null ? null : Carbon::parse($row->processed_at, 'UTC')->toISOString(),
            ])->all(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ];
    }

    private function scopedSessions(stdClass $actor)
    {
        return DB::table('call_sessions')
            ->leftJoin('branches', 'branches.id', '=', 'call_sessions.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'call_sessions.team_id')
            ->leftJoin('employees', 'employees.id', '=', 'call_sessions.employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('crm_leads', 'crm_leads.id', '=', 'call_sessions.lead_id')
            ->leftJoin('crm_contacts', 'crm_contacts.id', '=', 'call_sessions.contact_id')
            ->leftJoin('call_dispositions', 'call_dispositions.call_session_id', '=', 'call_sessions.id')
            ->where('call_sessions.organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn ($q) => $q->where('call_sessions.branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn ($q) => $q->where('call_sessions.team_id', $actor->team_id))
            ->when($actor->role === 'employee', fn ($q) => $q->where('call_sessions.employee_id', $actor->id));
    }

    /**
     * Explicit field allowlist; excludes encrypted destination and all recording fields/hints.
     */
    private function presentSession(stdClass $row): array
    {
        $metadata = $row->metadata === null ? null : json_decode($row->metadata, true);

        return [
            'id' => $row->id,
            'request_id' => $row->request_id,
            'direction' => $row->direction,
            'purpose' => $row->purpose,
            'provider' => $row->provider,
            'provider_call_id' => $row->provider_call_id,
            'public_identity' => $row->public_identity,
            'destination_masked' => $row->destination_masked,
            'state' => $row->state,
            'terminal_outcome' => $row->terminal_outcome,
            'provider_status' => $row->provider_status,
            'branch_id' => $row->branch_id,
            'branch_name' => $row->branch_name ?? null,
            'team_id' => $row->team_id,
            'team_name' => $row->team_name ?? null,
            'employee_id' => $row->employee_id,
            'employee_name' => $row->employee_name ?? null,
            'lead_id' => $row->lead_id,
            'lead_title' => $row->lead_title ?? null,
            'contact_id' => $row->contact_id,
            'contact_name' => $row->contact_name ?? null,
            'duration_seconds' => $row->duration_seconds === null ? null : (int) $row->duration_seconds,
            'customer_duration_seconds' => $row->customer_duration_seconds === null ? null : (int) $row->customer_duration_seconds,
            'reconcile_attempts' => (int) $row->reconcile_attempts,
            'requested_at' => Carbon::parse($row->requested_at, 'UTC')->toISOString(),
            'ringing_at' => $row->ringing_at === null ? null : Carbon::parse($row->ringing_at, 'UTC')->toISOString(),
            'connected_at' => $row->connected_at === null ? null : Carbon::parse($row->connected_at, 'UTC')->toISOString(),
            'ended_at' => $row->ended_at === null ? null : Carbon::parse($row->ended_at, 'UTC')->toISOString(),
            'disposition' => $row->disposition_id === null ? null : [
                'id' => $row->disposition_id,
                'status' => $row->disposition_status,
                'technical_outcome' => $row->disposition_technical_outcome,
            ],
            'dispatch_error' => is_array($metadata) ? ($metadata['dispatch_error'] ?? null) : null,
        ];
    }

    private function presentLeg(stdClass $row): array
    {
        return [
            'id' => $row->id,
            'role' => $row->role,
            'provider_leg_id' => $row->provider_leg_id,
            'employee_id' => $row->employee_id,
            'employee_name' => $row->employee_name ?? null,
            'endpoint_masked' => $row->endpoint_masked,
            'transfer_order' => (int) $row->transfer_order,
            'state' => $row->state,
            'terminal_outcome' => $row->terminal_outcome,
            'disposition_candidate' => (bool) $row->disposition_candidate,
            'started_at' => $row->started_at === null ? null : Carbon::parse($row->started_at, 'UTC')->toISOString(),
            'ringing_at' => $row->ringing_at === null ? null : Carbon::parse($row->ringing_at, 'UTC')->toISOString(),
            'connected_at' => $row->connected_at === null ? null : Carbon::parse($row->connected_at, 'UTC')->toISOString(),
            'ended_at' => $row->ended_at === null ? null : Carbon::parse($row->ended_at, 'UTC')->toISOString(),
            'duration_seconds' => $row->duration_seconds === null ? null : (int) $row->duration_seconds,
        ];
    }

    private function maskPhone(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (Str::length($digits) >= 4) {
            return '••••'.Str::substr($digits, -4);
        }

        return '••••';
    }

    private function findScopedSession(stdClass $actor, string $id): stdClass
    {
        return $this->scopedSessions($actor)
            ->where('call_sessions.id', $id)
            ->firstOrFail([
                'call_sessions.*',
                'branches.name as branch_name',
                'teams.name as team_name',
                'users.name as employee_name',
                'crm_leads.title as lead_title',
                'crm_contacts.name as contact_name',
                'call_dispositions.id as disposition_id',
                'call_dispositions.status as disposition_status',
                'call_dispositions.technical_outcome as disposition_technical_outcome',
            ]);
    }

    private function sameLastTenDigits(string $first, string $second): bool
    {
        $firstDigits = preg_replace('/\D+/', '', $first) ?? '';
        $secondDigits = preg_replace('/\D+/', '', $second) ?? '';
        $firstTail = Str::length($firstDigits) > 10 ? Str::substr($firstDigits, -10) : $firstDigits;
        $secondTail = Str::length($secondDigits) > 10 ? Str::substr($secondDigits, -10) : $secondDigits;

        return $firstTail !== '' && $firstTail === $secondTail;
    }
}
