<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TelephonyOutboundTest extends TestCase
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
            'telephony.contact_windows.enforce' => false,
            'telephony.dnd.require_fresh_scrub' => false,
        ]);
        DB::table('employees')->whereIn('id', ['neha', 'rohan', 'sana'])->update([
            'endpoint' => Crypt::encryptString('+919800000010'),
            'manual_dial_enabled' => true,
        ]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function createLead(string $actor = 'mira', string $branch = 'bengaluru', string $owner = 'neha', string $phone = '+91 98765 11111'): array
    {
        $this->signIn($actor);

        return $this->postJson('/api/v1/crm/leads', [
            'name' => 'Priya Nair',
            'phone' => $phone,
            'country' => 'IN',
            'title' => 'Product enquiry',
            'branch_id' => $branch,
            'owner_id' => $owner,
            'request_id' => (string) Str::uuid(),
        ])->assertCreated()->json('data');
    }

    public function test_dial_allowlist_contact_windows_preferences_dnd_and_cross_branch_customer_cap(): void
    {
        $this->signIn('neha');

        // International and premium numbers are blocked by allowlist.
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+442079460192',
            'country' => 'GB',
        ])->assertStatus(422);

        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+911800123456',
            'country' => 'IN',
        ])->assertStatus(422);

        // Contact window enforcement outside 09:00-21:00 Asia/Kolkata.
        config(['telephony.contact_windows.enforce' => true, 'telephony.contact_windows.start_hour' => 9, 'telephony.contact_windows.end_hour' => 21]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 22:30:00', 'Asia/Kolkata')->utc());
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876543210',
            'country' => 'IN',
        ])->assertStatus(422);
        CarbonImmutable::setTestNow();
        config(['telephony.contact_windows.enforce' => false]);

        // Contact preference opt-out and DND checks block calling.
        $lead = $this->createLead('mira', 'bengaluru', 'neha', '+91 98765 22222');
        $contactId = DB::table('crm_leads')->where('id', $lead['id'])->value('contact_id');

        $this->signIn('mira');
        $this->putJson('/api/v1/privacy/contacts/'.$contactId.'/preferences', [
            'channel' => 'call',
            'purpose' => 'marketing',
            'state' => 'opted_out',
            'source' => 'ivr',
        ])->assertOk();

        $this->signIn('neha');
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'lead_id' => $lead['id'],
            'purpose' => 'lead_follow_up',
        ])->assertStatus(422);

        // Grant call preference back, then test DND scrub requirement.
        $this->signIn('mira');
        $this->putJson('/api/v1/privacy/contacts/'.$contactId.'/preferences', [
            'channel' => 'call',
            'purpose' => 'marketing',
            'state' => 'granted',
            'source' => 'web_form',
        ])->assertOk();
        DB::table('crm_contacts')->where('id', $contactId)->update(['dnd_status' => 'dnd']);

        $this->signIn('neha');
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'lead_id' => $lead['id'],
        ])->assertStatus(422);

        // Clear DND and verify cross-branch daily customer cap blocks Pune without leaking Bengaluru.
        DB::table('crm_contacts')->where('id', $contactId)->update([
            'dnd_status' => 'clear',
            'dnd_checked_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        config(['telephony.dnd.require_fresh_scrub' => true, 'telephony.limits.customer_daily_calls' => 1]);

        $call = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'lead_id' => $lead['id'],
        ])->assertCreated();
        $this->postJson('/api/v1/telephony/calls/'.$call->json('data.id').'/events', [
            'type' => 'terminal',
            'terminal_outcome' => 'no_answer',
        ])->assertOk();
        $this->postJson('/api/v1/telephony/calls/'.$call->json('data.id').'/disposition', [
            'one_tap' => true,
        ])->assertOk();

        // Same phone in Pune branch hits generic customer daily cap (429) without cross-branch leak.
        $puneLead = $this->createLead('anika', 'pune', 'sana', '+91 98765 22222');
        $puneContactId = DB::table('crm_leads')->where('id', $puneLead['id'])->value('contact_id');
        DB::table('crm_contacts')->where('id', $puneContactId)->update([
            'dnd_status' => 'clear',
            'dnd_checked_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $this->signIn('sana');
        $denied = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'lead_id' => $puneLead['id'],
        ])->assertStatus(429);
        $this->assertStringNotContainsString('bengaluru', strtolower($denied->getContent()));
    }

    public function test_account_concurrency_with_inbound_headroom_and_manual_lead_resolution(): void
    {
        config([
            'telephony.limits.account_max_concurrency' => 3,
            'telephony.limits.reserved_inbound_headroom' => 2,
        ]);

        // Only 1 outbound slot is available because 2 slots are reserved for inbound headroom.
        $this->signIn('neha');
        $call = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876533333',
            'country' => 'IN',
        ])->assertCreated();
        // Manual dial auto-created a traceable branch enquiry lead.
        $this->assertNotNull($call->json('data.lead_id'));

        // A second employee is blocked by account concurrency headroom.
        $this->signIn('rohan');
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876544444',
            'country' => 'IN',
        ])->assertStatus(429);
    }

    public function test_one_tap_catalog_disposition_idempotent_follow_up_task_and_tl_correction(): void
    {
        $this->signIn('anika');
        $stageNew = $this->postJson('/api/v1/crm/catalog-settings', [
            'kind' => 'stage',
            'label' => 'New enquiry',
            'options' => ['initial' => true, 'next' => []],
        ])->assertCreated()->json('data.id');
        $stageQualified = $this->postJson('/api/v1/crm/catalog-settings', [
            'kind' => 'stage',
            'label' => 'Qualified',
            'options' => ['initial' => false, 'next' => []],
        ])->assertCreated()->json('data.id');
        $this->patchJson('/api/v1/crm/catalog-settings/'.$stageNew, [
            'revision' => 1,
            'label' => 'New enquiry',
            'archived' => false,
            'options' => ['initial' => true, 'next' => [$stageQualified]],
        ])->assertOk();
        $dispCatalog = $this->postJson('/api/v1/crm/catalog-settings', [
            'kind' => 'disposition',
            'label' => 'Interested - Send quote',
            'options' => ['note_required' => true],
        ])->assertCreated()->json('data.id');

        $lead = $this->createLead('mira', 'bengaluru', 'neha', '+91 98765 55555');

        // 1) Unanswered call -> one-tap confirmation + retry task idempotency.
        $this->signIn('neha');
        $firstCall = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'lead_id' => $lead['id'],
        ])->assertCreated();
        $firstCallId = $firstCall->json('data.id');
        $this->postJson('/api/v1/telephony/calls/'.$firstCallId.'/events', [
            'type' => 'terminal',
            'terminal_outcome' => 'no_answer',
        ])->assertOk();

        $dispReqId = (string) Str::uuid();
        $this->postJson('/api/v1/telephony/calls/'.$firstCallId.'/disposition', [
            'request_id' => $dispReqId,
            'one_tap' => true,
            'create_retry_task' => true,
        ])->assertOk()->assertJsonPath('replayed', false);

        // Retrying the same disposition request_id replays without creating a second task.
        $this->postJson('/api/v1/telephony/calls/'.$firstCallId.'/disposition', [
            'request_id' => $dispReqId,
            'one_tap' => true,
            'create_retry_task' => true,
        ])->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(1, DB::table('tasks')->count());

        // Place callback directly from the task!
        $taskId = DB::table('tasks')->value('id');
        $callback = $this->postJson('/api/v1/telephony/tasks/'.$taskId.'/call', [
            'request_id' => (string) Str::uuid(),
        ])->assertCreated();
        $callbackId = $callback->json('data.id');
        $this->assertSame(1, (int) DB::table('tasks')->where('id', $taskId)->value('attempts'));

        // Complete the first task.
        $this->patchJson('/api/v1/telephony/tasks/'.$taskId, ['status' => 'completed'])->assertOk();

        // 2) Answered callback -> rejects one_tap, requires notes for catalog disposition, transitions stage.
        $this->postJson('/api/v1/telephony/calls/'.$callbackId.'/events', [
            'type' => 'answered',
        ])->assertOk();
        $this->postJson('/api/v1/telephony/calls/'.$callbackId.'/events', [
            'type' => 'terminal',
            'terminal_outcome' => 'completed',
            'duration_seconds' => 90,
        ])->assertOk();

        $this->postJson('/api/v1/telephony/calls/'.$callbackId.'/disposition', [
            'one_tap' => true,
        ])->assertStatus(422);

        $this->postJson('/api/v1/telephony/calls/'.$callbackId.'/disposition', [
            'catalog_item_id' => $dispCatalog,
            'stage_id' => $stageQualified,
        ])->assertStatus(422);

        // Team Leader (arjun) resolves neha's pending disposition with reason + notes + follow-up.
        $this->signIn('arjun');
        $resolved = $this->postJson('/api/v1/telephony/calls/'.$callbackId.'/disposition', [
            'request_id' => (string) Str::uuid(),
            'catalog_item_id' => $dispCatalog,
            'stage_id' => $stageQualified,
            'notes' => 'Customer confirmed budget and timeline.',
            'follow_up_at' => now('UTC')->addDay()->toIso8601String(),
        ])->assertStatus(422); // Reason required when TL resolves employee's disposition!

        $this->postJson('/api/v1/telephony/calls/'.$callbackId.'/disposition', [
            'request_id' => (string) Str::uuid(),
            'catalog_item_id' => $dispCatalog,
            'stage_id' => $stageQualified,
            'notes' => 'Customer confirmed budget and timeline.',
            'reason' => 'Employee ended shift before wrapping up.',
            'follow_up_at' => now('UTC')->addDay()->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.disposition.status', 'completed');

        $dispId = DB::table('call_dispositions')->where('call_session_id', $callbackId)->value('id');
        // Append correction while retaining original accountable_employee_id = neha.
        $this->postJson('/api/v1/telephony/dispositions/'.$dispId.'/correct', [
            'outcome_label' => 'Qualified - Demo scheduled',
            'reason' => 'Updated after QA call review.',
        ])->assertOk();

        $dispRow = DB::table('call_dispositions')->where('id', $dispId)->first();
        $this->assertSame('neha', $dispRow->accountable_employee_id);
        $this->assertSame('Qualified - Demo scheduled', $dispRow->outcome_label);
        $this->assertSame(2, DB::table('call_disposition_events')->where('call_disposition_id', $dispId)->count());

        // Verify lead stage transitioned to Qualified.
        $this->getJson('/api/v1/crm/leads/'.$lead['id'])
            ->assertOk()
            ->assertJsonPath('data.attribution.stage.id', $stageQualified);
    }

    public function test_offboarding_moves_pending_dispositions_and_tasks_to_supervisor_queue(): void
    {
        $lead = $this->createLead('mira', 'bengaluru', 'neha', '+91 98765 66666');
        $this->signIn('neha');
        $call = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'lead_id' => $lead['id'],
        ])->assertCreated();
        $callId = $call->json('data.id');
        $this->postJson('/api/v1/telephony/calls/'.$callId.'/events', [
            'type' => 'terminal',
            'terminal_outcome' => 'completed',
            'duration_seconds' => 30,
        ])->assertOk();

        $orgId = DB::table('employees')->where('id', 'neha')->value('organization_id');
        DB::table('tasks')->insert([
            'id' => (string) Str::ulid(),
            'organization_id' => $orgId,
            'branch_id' => 'bengaluru',
            'team_id' => 'blr-intake',
            'assigned_employee_id' => 'neha',
            'lead_id' => $lead['id'],
            'kind' => 'follow_up',
            'title' => 'Open follow-up before offboarding',
            'status' => 'open',
            'due_at' => now('UTC')->addHour()->format('Y-m-d H:i:s.u'),
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        // Mira (Branch Admin) offboards Neha.
        $this->signIn('mira');
        $revision = (int) DB::table('employees')->where('id', 'neha')->value('revision');
        $this->postJson('/api/v1/workforce/employees/neha/deactivate', [
            'revision' => $revision,
            'reason' => 'Employee resigned.',
        ])->assertNoContent();

        $disp = DB::table('call_dispositions')->where('call_session_id', $callId)->first();
        $this->assertSame('supervisor_queue', $disp->status);
        $this->assertSame('neha', $disp->accountable_employee_id);

        $task = DB::table('tasks')->where('lead_id', $lead['id'])->first();
        $this->assertNull($task->assigned_employee_id);
        $this->assertSame('escalated', $task->status);

        // Team Leader (arjun) sees the supervisor_queue disposition and can resolve it.
        $this->signIn('arjun');
        $this->getJson('/api/v1/telephony/dispositions/pending')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'supervisor_queue');
    }

    public function test_employee_can_configure_self_service_endpoint_and_dial_domestic_number(): void
    {
        DB::table('employees')->where('id', 'anika')->update(['endpoint' => null, 'manual_dial_enabled' => true]);
        $this->signIn('anika');

        $this->getJson('/api/v1/telephony/admission-context')
            ->assertOk()
            ->assertJsonPath('data.endpoint_configured', false)
            ->assertJsonPath('data.endpoint_masked', null);

        $this->putJson('/api/v1/telephony/endpoint', [
            'endpoint' => '9876543210',
            'country' => 'IN',
        ])->assertOk()
            ->assertJsonPath('data.endpoint_configured', true)
            ->assertJsonPath('data.endpoint_masked', '••••3210');

        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '9876512345',
            'country' => 'IN',
        ])->assertCreated()
            ->assertJsonPath('data.destination_masked', '••••2345');
    }

    public function test_abort_and_delete_stuck_calls_and_reject_exophone_as_personal_endpoint(): void
    {
        config(['telephony.exotel.numbers' => ['08047286302']]);
        $this->signIn('neha');

        // Reject setting the company ExoPhone as an employee's personal endpoint.
        $this->putJson('/api/v1/telephony/endpoint', [
            'endpoint' => '08047286302',
            'country' => 'IN',
        ])->assertStatus(422);

        // Create a call that gets accepted by FakeProvider, then abort it while requested.
        $call = $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '9876598765',
            'country' => 'IN',
        ])->assertCreated();
        $callId = $call->json('data.id');

        // Provider-accepted call cannot be deleted (409), must be aborted.
        $this->deleteJson('/api/v1/telephony/calls/'.$callId)->assertStatus(409);

        $this->postJson('/api/v1/telephony/calls/'.$callId.'/abort')
            ->assertOk()
            ->assertJsonPath('data.state', 'terminal')
            ->assertJsonPath('data.terminal_outcome', 'cancelled');

        // Aborted pre-connect call unblocks placing a new call immediately.
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '9876598766',
            'country' => 'IN',
        ])->assertCreated();

        // A local unaccepted call (provider_call_id = null) can be deleted cleanly.
        $orphanId = (string) Str::ulid();
        $orgId = DB::table('employees')->where('id', 'neha')->value('organization_id');
        DB::table('call_sessions')->insert([
            'id' => $orphanId,
            'organization_id' => $orgId,
            'branch_id' => 'bengaluru',
            'team_id' => 'blr-intake',
            'employee_id' => 'neha',
            'direction' => 'outbound',
            'purpose' => 'manual',
            'provider' => 'exotel',
            'provider_account_key' => 'sece610',
            'provider_call_id' => null,
            'request_id' => (string) Str::uuid(),
            'state' => 'requested',
            'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $this->deleteJson('/api/v1/telephony/calls/'.$orphanId)->assertNoContent();
        $this->assertDatabaseMissing('call_sessions', ['id' => $orphanId]);
    }
}
