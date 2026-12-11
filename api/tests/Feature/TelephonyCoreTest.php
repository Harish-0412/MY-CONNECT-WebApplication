<?php

namespace Tests\Feature;

use App\Crm\ContactPhones;
use App\Models\User;
use App\Telephony\CallLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TelephonyCoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config([
            'identity.require_mfa' => false,
            'crm.index_key' => base64_encode(random_bytes(32)),
            'telephony.provider' => 'fake',
            'telephony.webhook_secret' => 'test-webhook-secret',
        ]);
        DB::table('employees')->where('id', 'neha')->update([
            'endpoint' => Crypt::encryptString('+919800000001'),
        ]);
        DB::table('employees')->where('id', 'rohan')->update([
            'endpoint' => Crypt::encryptString('+919800000002'),
        ]);
        DB::table('employees')->whereIn('id', ['neha', 'rohan', 'sana'])->update(['manual_dial_enabled' => true]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function createLead(string $employee = 'neha', string $phone = '+91 98765 43210'): string
    {
        $this->signIn('mira');
        $lead = $this->postJson('/api/v1/crm/leads', [
            'name' => 'Asha Verma',
            'phone' => $phone,
            'country' => 'IN',
            'title' => 'Inbound enquiry',
            'branch_id' => 'bengaluru',
            'owner_id' => $employee,
            'request_id' => (string) Str::uuid(),
        ])->assertCreated()->json('data');

        return $lead['id'];
    }

    public function test_manual_dial_requires_a_recorded_per_person_grant(): void
    {
        DB::table('employees')->where('id', 'neha')->update(['manual_dial_enabled' => false]);
        $this->signIn('anika');
        $this->assertContains('telephony.call', $this->getJson('/api/v1/me')->assertOk()->json('data.permissions'));
        $this->assertNotContains('telephony.manual_dial', $this->getJson('/api/v1/me')->assertOk()->json('data.permissions'));
        $this->signIn('neha');
        $this->assertNotContains('telephony.manual_dial', $this->getJson('/api/v1/me')->assertOk()->json('data.permissions'));
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(), 'destination' => '+919876543210', 'country' => 'IN',
        ])->assertForbidden();

        $this->signIn('mira');
        $this->patchJson('/api/v1/workforce/employees/neha', [
            'name' => 'Neha Menon', 'role' => 'employee', 'branch_id' => 'bengaluru', 'team_id' => 'blr-intake',
            'revision' => 1, 'manual_dial_enabled' => true,
        ])->assertUnprocessable();
        $this->patchJson('/api/v1/workforce/employees/neha', [
            'name' => 'Neha Menon', 'role' => 'employee', 'branch_id' => 'bengaluru', 'team_id' => 'blr-intake',
            'revision' => 1, 'manual_dial_enabled' => true, 'reason' => 'Approved outbound calling exception',
        ])->assertNoContent();
        $this->getJson('/api/v1/workforce/employees/neha')->assertOk()->assertJsonPath('data.manual_dial_enabled', true);
        $this->patchJson('/api/v1/workforce/employees/neha', [
            'name' => 'Neha Menon', 'role' => 'employee', 'branch_id' => 'bengaluru', 'team_id' => 'blr-intake',
            'revision' => 2,
        ])->assertNoContent();
        $this->getJson('/api/v1/workforce/employees/neha')->assertOk()->assertJsonPath('data.manual_dial_enabled', true);

        $this->signIn('neha');
        $this->assertContains('telephony.manual_dial', $this->getJson('/api/v1/me')->assertOk()->json('data.permissions'));

        $this->signIn('mira');
        $this->patchJson('/api/v1/workforce/employees/neha', [
            'name' => 'Neha Menon', 'role' => 'employee', 'branch_id' => 'bengaluru', 'team_id' => 'blr-intake',
            'revision' => 3, 'manual_dial_enabled' => false, 'reason' => 'Exception ended',
        ])->assertNoContent();
        $this->signIn('neha');
        $this->assertNotContains('telephony.manual_dial', $this->getJson('/api/v1/me')->assertOk()->json('data.permissions'));
    }

    public function test_outbound_call_idempotency_monotonic_lifecycle_and_disposition_guard(): void
    {
        $leadId = $this->createLead('neha');
        $this->signIn('neha');

        $requestId = (string) Str::uuid();
        $created = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => $requestId,
            'lead_id' => $leadId,
            'purpose' => 'lead_follow_up',
        ])->assertCreated();

        $callId = $created->json('data.id');
        $providerCallId = $created->json('data.provider_call_id');
        $this->assertFalse($created->json('replayed'));
        $this->assertSame('requested', $created->json('data.state'));
        $this->assertCount(2, $created->json('data.legs'));
        $this->assertArrayNotHasKey('recording', $created->json('data'));
        $this->assertArrayNotHasKey('recording_url', $created->json('data'));

        // Idempotent replay returns existing session without creating a duplicate admission.
        $replayed = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => $requestId,
            'lead_id' => $leadId,
            'purpose' => 'lead_follow_up',
        ])->assertOk();
        $this->assertTrue($replayed->json('replayed'));
        $this->assertSame($callId, $replayed->json('data.id'));
        $this->assertSame(1, DB::table('call_sessions')->count());

        // Second active call for the same employee is blocked with 409.
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876500001',
            'country' => 'IN',
        ])->assertStatus(409);

        // Unauthenticated webhook is rejected.
        $this->postJson('/api/v1/telephony/webhooks/fake', [
            'event_id' => 'evt-bad',
            'call_id' => $providerCallId,
            'type' => 'ringing',
        ])->assertForbidden();

        // Authenticated ringing -> answered -> terminal progression.
        $this->withHeader('X-Telephony-Webhook-Token', 'test-webhook-secret')
            ->postJson('/api/v1/telephony/webhooks/fake', [
                'event_id' => 'evt-1',
                'call_id' => $providerCallId,
                'type' => 'ringing',
                'occurred_at' => '2026-12-09T10:00:01Z',
            ])->assertStatus(202);

        $this->withHeader('X-Telephony-Webhook-Token', 'test-webhook-secret')
            ->postJson('/api/v1/telephony/webhooks/fake', [
                'event_id' => 'evt-2',
                'call_id' => $providerCallId,
                'type' => 'answered',
                'occurred_at' => '2026-12-09T10:00:05Z',
            ])->assertStatus(202);

        $this->withHeader('X-Telephony-Webhook-Token', 'test-webhook-secret')
            ->postJson('/api/v1/telephony/webhooks/fake', [
                'event_id' => 'evt-3',
                'call_id' => $providerCallId,
                'type' => 'terminal',
                'terminal_outcome' => 'completed',
                'duration_seconds' => 65,
                'occurred_at' => '2026-12-09T10:01:10Z',
            ])->assertStatus(202);

        // Duplicate delivery returns 200 duplicate without side effects.
        $this->withHeader('X-Telephony-Webhook-Token', 'test-webhook-secret')
            ->postJson('/api/v1/telephony/webhooks/fake', [
                'event_id' => 'evt-3',
                'call_id' => $providerCallId,
                'type' => 'terminal',
            ])->assertOk()->assertJsonPath('data.status', 'duplicate');

        // Out-of-order ringing event cannot reopen a terminal call.
        $this->withHeader('X-Telephony-Webhook-Token', 'test-webhook-secret')
            ->postJson('/api/v1/telephony/webhooks/fake', [
                'event_id' => 'evt-late-ringing',
                'call_id' => $providerCallId,
                'type' => 'ringing',
                'occurred_at' => '2026-12-09T10:00:02Z',
            ])->assertStatus(202);

        // Late recording_ready fact attaches recording privately without exposing it to employee.
        $this->withHeader('X-Telephony-Webhook-Token', 'test-webhook-secret')
            ->postJson('/api/v1/telephony/webhooks/fake', [
                'event_id' => 'evt-recording',
                'call_id' => $providerCallId,
                'type' => 'recording_ready',
                'recording_url' => 'https://recordings.example.test/rec-1.mp3',
                'occurred_at' => '2026-12-09T10:01:15Z',
            ])->assertStatus(202);

        $detail = $this->getJson('/api/v1/telephony/calls/'.$callId)->assertOk();
        $this->assertSame('terminal', $detail->json('data.state'));
        $this->assertSame('completed', $detail->json('data.terminal_outcome'));
        $this->assertSame(65, $detail->json('data.duration_seconds'));
        $this->assertSame('pending', $detail->json('data.disposition.status'));
        $this->assertStringNotContainsString('recordings.example.test', $detail->getContent());
        $this->assertSame(1, DB::table('call_recordings')->where('call_session_id', $callId)->count());

        // Pending disposition still blocks the next outbound call.
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876500002',
            'country' => 'IN',
        ])->assertStatus(409);

        // Resolving disposition unblocks subsequent outbound calls.
        $this->postJson('/api/v1/telephony/calls/'.$callId.'/disposition', [
            'outcome_label' => 'Interested - Send brochure',
            'notes' => 'Customer requested follow-up tomorrow.',
        ])->assertOk()->assertJsonPath('data.disposition.status', 'completed');

        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876500002',
            'country' => 'IN',
        ])->assertCreated();
    }

    public function test_exotel_adapter_dispatch_timeout_and_stale_call_reconciliation(): void
    {
        config([
            'telephony.provider' => 'exotel',
            'telephony.exotel.subdomain' => 'api.exotel.com',
            'telephony.exotel.account_sid' => 'sece610',
            'telephony.exotel.api_key' => 'test-key',
            'telephony.exotel.api_token' => 'test-token',
            'telephony.exotel.numbers' => ['08047286302'],
            'telephony.stale_minutes' => 1,
        ]);

        Http::fake([
            'api.exotel.com/v1/Accounts/sece610/Calls/connect.json' => Http::sequence()
                ->push(['Call' => ['Sid' => 'exo-call-1', 'Status' => 'in-progress']], 200)
                ->pushStatus(503),
            'api.exotel.com/v1/Accounts/sece610/Calls/exo-call-1.json' => Http::response([
                'Call' => [
                    'Sid' => 'exo-call-1',
                    'Status' => 'completed',
                    'Duration' => 52,
                    'ConversationDuration' => 44,
                    'DateUpdated' => '2026-12-09 10:15:00',
                ],
            ], 200),
        ]);

        $this->signIn('neha');
        $created = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876543211',
            'country' => 'IN',
        ])->assertCreated();

        $callId = $created->json('data.id');
        $this->assertSame('exotel', $created->json('data.provider'));
        $this->assertSame('exo-call-1', $created->json('data.provider_call_id'));

        // Backdate requested_at & last_event_at so reconciliation picks up the stale session.
        DB::table('call_sessions')->where('id', $callId)->update([
            'requested_at' => now('UTC')->subMinutes(10)->format('Y-m-d H:i:s.u'),
            'last_event_at' => now('UTC')->subMinutes(10)->format('Y-m-d H:i:s.u'),
        ]);

        $this->signIn('anika');
        $this->postJson('/api/v1/telephony/reconcile')
            ->assertOk()
            ->assertJsonPath('data.checked', 1)
            ->assertJsonPath('data.reconciled', 1);

        $this->signIn('neha');
        $reconciled = $this->getJson('/api/v1/telephony/calls/'.$callId)->assertOk();
        $this->assertSame('terminal', $reconciled->json('data.state'));
        $this->assertSame('completed', $reconciled->json('data.terminal_outcome'));
        $this->assertSame(52, $reconciled->json('data.duration_seconds'));
        $this->assertSame(44, $reconciled->json('data.customer_duration_seconds'));

        // Resolve disposition, then test uncertain 5xx dispatch keeps admission reserved.
        $this->postJson('/api/v1/telephony/calls/'.$callId.'/disposition', [
            'outcome_label' => 'Completed',
        ])->assertOk();

        $uncertain = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876543212',
            'country' => 'IN',
        ])->assertCreated();

        $this->assertSame('uncertain', DB::table('call_admissions')->where('call_session_id', $uncertain->json('data.id'))->value('status'));
    }

    public function test_scope_privacy_suppression_and_quarantined_unmapped_events(): void
    {
        $leadId = $this->createLead('neha', '+91 98765 44444');
        $phones = app(ContactPhones::class);
        $indexId = $phones->lookup('org-1', '+919876544444');
        if ($indexId === null) {
            $indexId = DB::table('crm_contacts')
                ->join('crm_leads', 'crm_leads.contact_id', '=', 'crm_contacts.id')
                ->where('crm_leads.id', $leadId)
                ->value('crm_contacts.phone_index_id');
        }
        $orgId = DB::table('employees')->where('id', 'neha')->value('organization_id');
        DB::table('crm_suppressions')->insert([
            'id' => (string) Str::ulid(),
            'organization_id' => $orgId,
            'phone_index_id' => $indexId,
            'reason' => 'opt_out',
            'source' => 'privacy_case',
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        $this->signIn('neha');
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'lead_id' => $leadId,
        ])->assertStatus(422);

        // Unmapped webhook gets quarantined in provider_event_inbox.
        $this->withHeader('X-Telephony-Webhook-Token', 'test-webhook-secret')
            ->postJson('/api/v1/telephony/webhooks/fake', [
                'event_id' => 'evt-orphan',
                'call_id' => 'fake-unknown-call',
                'type' => 'ringing',
            ])->assertStatus(202);

        $this->assertSame('quarantined', DB::table('provider_event_inbox')->where('event_key', 'evt-orphan')->value('processing_status'));

        // Non-super-admin cannot access inbox or reconcile.
        $this->getJson('/api/v1/telephony/inbox')->assertForbidden();
        $this->postJson('/api/v1/telephony/reconcile')->assertForbidden();

        // Super admin can inspect inbox.
        $this->signIn('anika');
        $this->getJson('/api/v1/telephony/inbox')
            ->assertOk()
            ->assertJsonPath('data.0.event_key', 'evt-orphan')
            ->assertJsonPath('data.0.processing_status', 'quarantined');

        // Reconcile marks missing provider details as uncertain after max attempts.
        config(['telephony.max_reconcile_attempts' => 1, 'telephony.stale_minutes' => 1]);
        $sessionId = (string) Str::ulid();
        DB::table('call_sessions')->insert([
            'id' => $sessionId,
            'organization_id' => $orgId,
            'branch_id' => 'bengaluru',
            'team_id' => 'blr-intake',
            'employee_id' => 'neha',
            'direction' => 'outbound',
            'purpose' => 'manual',
            'provider' => 'fake',
            'provider_account_key' => 'fake-sandbox',
            'provider_call_id' => 'fake-missing-999',
            'request_id' => (string) Str::uuid(),
            'state' => 'requested',
            'requested_at' => now('UTC')->subMinutes(10)->format('Y-m-d H:i:s.u'),
            'last_event_at' => now('UTC')->subMinutes(10)->format('Y-m-d H:i:s.u'),
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        $summary = app(CallLifecycleService::class)->reconcileStaleCalls();
        $this->assertSame(1, $summary['uncertain']);
        $this->assertSame('uncertain', DB::table('call_sessions')->where('id', $sessionId)->value('terminal_outcome'));
    }

    public function test_exotel_connection_exception_marks_admission_uncertain(): void
    {
        config([
            'telephony.provider' => 'exotel',
            'telephony.exotel.subdomain' => 'api.exotel.com',
            'telephony.exotel.account_sid' => 'sece610',
            'telephony.exotel.api_key' => 'test-key',
            'telephony.exotel.api_token' => 'test-token',
            'telephony.exotel.numbers' => ['08047286302'],
        ]);

        Http::fake([
            'api.exotel.com/*' => fn () => throw new ConnectionException('cURL timeout'),
        ]);

        $this->signIn('neha');
        $response = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876543219',
            'country' => 'IN',
        ])->assertCreated();

        $this->assertSame('requested', $response->json('data.state'));
        $this->assertSame('uncertain', DB::table('call_admissions')->where('call_session_id', $response->json('data.id'))->value('status'));
    }
}
