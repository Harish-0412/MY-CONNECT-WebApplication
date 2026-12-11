<?php

namespace Tests\Feature;

use App\Models\User;
use App\Telephony\CallLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReportingMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now()]);
        config(['crm.index_key' => base64_encode(random_bytes(32))]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version]);
    }

    public function test_metrics_handle_outcomes_legs_duplicates_midnight_timezones_transfers_and_reconcile_across_views(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        // Set org timezone to Asia/Kolkata (+05:30). 2026-12-01 18:45 UTC = 2026-12-02 00:15 IST!
        DB::table('organizations')->where('id', 'my-connect')->update(['timezone' => 'Asia/Kolkata']);

        $phoneIndexId = (string) Str::ulid();
        DB::table('crm_phone_index')->insert([
            'id' => $phoneIndexId,
            'organization_id' => 'my-connect',
            'key_version' => 1,
            'digest' => hash('sha256', 'test-phone-1'),
        ]);

        $contactId = (string) Str::ulid();
        DB::table('crm_contacts')->insert([
            'id' => $contactId,
            'branch_id' => 'bengaluru',
            'phone_index_id' => $phoneIndexId,
            'encrypted_phone' => Crypt::encryptString('+919876543210'),
            'name' => 'Aarav Lead',
        ]);

        $campaignId = (string) Str::ulid();
        $sourceId = (string) Str::ulid();
        $stageOpenId = (string) Str::ulid();
        $stageConvertedId = (string) Str::ulid();

        DB::table('crm_catalog')->insert([
            ['id' => $campaignId, 'organization_id' => 'my-connect', 'branch_id' => null, 'kind' => 'campaign', 'label' => 'Winter Drive', 'archived' => false, 'revision' => 1, 'options' => json_encode([])],
            ['id' => $sourceId, 'organization_id' => 'my-connect', 'branch_id' => null, 'kind' => 'source', 'label' => 'Web Form', 'archived' => false, 'revision' => 1, 'options' => json_encode([])],
            ['id' => $stageOpenId, 'organization_id' => 'my-connect', 'branch_id' => null, 'kind' => 'stage', 'label' => 'New', 'archived' => false, 'revision' => 1, 'options' => json_encode(['initial' => true, 'next' => [$stageConvertedId]])],
            ['id' => $stageConvertedId, 'organization_id' => 'my-connect', 'branch_id' => null, 'kind' => 'stage', 'label' => 'Converted', 'archived' => false, 'revision' => 1, 'options' => json_encode(['initial' => false, 'next' => [], 'converted' => true])],
        ]);

        // Lead created on Dec 1 IST (2026-12-01 10:00 IST = 04:30 UTC), reassigned later, converted on Dec 3 IST (late conversion!)
        $leadId = (string) Str::ulid();
        DB::table('crm_leads')->insert([
            'id' => $leadId,
            'contact_id' => $contactId,
            'team_id' => 'blr-follow-up', // Reassigned from blr-intake -> blr-follow-up
            'owner_id' => 'rohan',
            'owner_name' => 'Rohan Das',
            'created_by' => 'arjun',
            'request_id' => (string) Str::uuid(),
            'title' => 'Enterprise Enquiry',
            'created_at' => '2026-12-01 04:30:00.000000',
            'attribution' => json_encode([
                'stage' => ['id' => $stageConvertedId, 'label' => 'Converted', 'options' => ['converted' => true]],
                'campaign' => ['id' => $campaignId, 'label' => 'Winter Drive'],
                'source' => ['id' => $sourceId, 'label' => 'Web Form'],
            ]),
        ]);

        // Open non-converted lead for ageing check
        $openLeadId = (string) Str::ulid();
        DB::table('crm_leads')->insert([
            'id' => $openLeadId,
            'contact_id' => $contactId,
            'team_id' => 'blr-intake',
            'owner_id' => 'neha',
            'owner_name' => 'Neha Menon',
            'created_by' => 'arjun',
            'request_id' => (string) Str::uuid(),
            'title' => 'Open Lead',
            'created_at' => '2026-12-01 06:00:00.000000',
            'attribution' => json_encode([
                'stage' => ['id' => $stageOpenId, 'label' => 'New'],
                'campaign' => ['id' => $campaignId, 'label' => 'Winter Drive'],
                'source' => ['id' => $sourceId, 'label' => 'Web Form'],
            ]),
        ]);

        DB::table('crm_lead_events')->insert([
            [
                'id' => (string) Str::ulid(),
                'lead_id' => $leadId,
                'actor_id' => 'arjun',
                'actor_name' => 'Arjun Nair',
                'kind' => 'lead.created',
                'occurred_at' => '2026-12-01 04:30:00.000000',
                'attribution' => json_encode(['stage' => ['id' => $stageOpenId, 'label' => 'New']]),
            ],
            [
                'id' => (string) Str::ulid(),
                'lead_id' => $leadId,
                'actor_id' => 'rohan',
                'actor_name' => 'Rohan Das',
                'kind' => 'lead.attribution_changed',
                'occurred_at' => '2026-12-03 05:00:00.000000', // Late conversion on Dec 3
                'attribution' => json_encode(['stage' => ['id' => $stageConvertedId, 'label' => 'Converted', 'options' => ['converted' => true]]]),
            ],
        ]);

        // Call 1: Answered outbound call with multiple call legs (transfer), spanning midnight UTC/IST, Neha transferred later in employees table
        $call1 = (string) Str::ulid();
        DB::table('call_sessions')->insert([
            'id' => $call1,
            'organization_id' => 'my-connect',
            'branch_id' => 'bengaluru',
            'team_id' => 'blr-intake', // Snapshot at call time!
            'employee_id' => 'neha',
            'lead_id' => $leadId,
            'contact_id' => $contactId,
            'phone_index_id' => $phoneIndexId,
            'direction' => 'outbound',
            'purpose' => 'lead_follow_up',
            'provider' => 'fake',
            'provider_account_key' => 'fake-account',
            'provider_call_id' => 'prov-call-1',
            'request_id' => (string) Str::uuid(),
            'state' => 'terminal',
            'terminal_outcome' => 'completed',
            'requested_at' => '2026-12-01 04:35:00.000000', // 300s after lead created -> FRT = 300s
            'connected_at' => '2026-12-01 04:35:15.000000',
            'ended_at' => '2026-12-01 04:37:15.000000',
            'duration_seconds' => 150,
            'customer_duration_seconds' => 120, // Overlapping leg must NOT inflate talk time beyond 120s
            'created_at' => '2026-12-01 04:35:00.000000',
            'updated_at' => '2026-12-01 04:37:15.000000',
        ]);
        DB::table('call_legs')->insert([
            ['id' => (string) Str::ulid(), 'call_session_id' => $call1, 'provider_leg_id' => 'leg-1', 'role' => 'agent', 'branch_id' => 'bengaluru', 'team_id' => 'blr-intake', 'employee_id' => 'neha', 'transfer_order' => 0, 'state' => 'terminal', 'duration_seconds' => 120],
            ['id' => (string) Str::ulid(), 'call_session_id' => $call1, 'provider_leg_id' => 'leg-2', 'role' => 'transfer_target', 'branch_id' => 'bengaluru', 'team_id' => 'blr-follow-up', 'employee_id' => 'rohan', 'transfer_order' => 1, 'state' => 'terminal', 'duration_seconds' => 90],
        ]);

        // Call 2: Missed call at 2026-12-01 18:45 UTC (= 2026-12-02 00:15 IST)
        $call2 = (string) Str::ulid();
        DB::table('call_sessions')->insert([
            'id' => $call2,
            'organization_id' => 'my-connect',
            'branch_id' => 'bengaluru',
            'team_id' => 'blr-intake',
            'employee_id' => 'neha',
            'lead_id' => $openLeadId,
            'contact_id' => $contactId,
            'phone_index_id' => $phoneIndexId,
            'direction' => 'outbound',
            'purpose' => 'lead_follow_up',
            'provider' => 'fake',
            'provider_account_key' => 'fake-account',
            'provider_call_id' => 'prov-call-2',
            'request_id' => (string) Str::uuid(),
            'state' => 'terminal',
            'terminal_outcome' => 'no_answer',
            'requested_at' => '2026-12-01 18:45:00.000000',
            'ended_at' => '2026-12-01 18:45:30.000000',
            'duration_seconds' => 0,
            'created_at' => '2026-12-01 18:45:00.000000',
            'updated_at' => '2026-12-01 18:45:30.000000',
        ]);

        // Apply duplicate provider events via CallLifecycleService: must NOT inflate call count or duration
        $lifecycle = app(CallLifecycleService::class);
        $lifecycle->applyNormalizedEvent(DB::table('call_sessions')->where('id', $call1)->first(), [
            'normalized_state' => 'terminal',
            'terminal_outcome' => 'completed',
            'occurred_at' => '2026-12-01T04:37:15Z',
            'duration_seconds' => 120,
            'customer_duration_seconds' => 120,
        ]);

        // Dispositions: 1 completed, 1 pending
        DB::table('call_dispositions')->insertOrIgnore([
            [
                'id' => (string) Str::ulid(),
                'call_session_id' => $call1,
                'organization_id' => 'my-connect',
                'branch_id' => 'bengaluru',
                'team_id' => 'blr-intake',
                'accountable_employee_id' => 'neha',
                'status' => 'completed',
                'technical_outcome' => 'completed',
                'outcome_label' => 'Qualified',
                'created_at' => '2026-12-01 04:37:20.000000',
                'resolved_at' => '2026-12-01 04:38:00.000000',
                'updated_at' => '2026-12-01 04:38:00.000000',
            ],
            [
                'id' => (string) Str::ulid(),
                'call_session_id' => $call2,
                'organization_id' => 'my-connect',
                'branch_id' => 'bengaluru',
                'team_id' => 'blr-intake',
                'accountable_employee_id' => 'neha',
                'status' => 'pending',
                'technical_outcome' => 'no_answer',
                'outcome_label' => null,
                'created_at' => '2026-12-01 18:45:35.000000',
                'resolved_at' => null,
                'updated_at' => '2026-12-01 18:45:35.000000',
            ],
        ]);

        // Tasks: 1 completed, 1 overdue open
        DB::table('tasks')->insert([
            ['id' => (string) Str::ulid(), 'organization_id' => 'my-connect', 'branch_id' => 'bengaluru', 'team_id' => 'blr-intake', 'assigned_employee_id' => 'neha', 'lead_id' => $leadId, 'kind' => 'follow_up', 'dedupe_key' => 't1', 'title' => 'T1', 'status' => 'completed', 'due_at' => '2026-12-01 08:00:00.000000', 'completed_at' => '2026-12-01 07:30:00.000000', 'created_at' => '2026-12-01 05:00:00.000000', 'updated_at' => '2026-12-01 07:30:00.000000'],
            ['id' => (string) Str::ulid(), 'organization_id' => 'my-connect', 'branch_id' => 'bengaluru', 'team_id' => 'blr-intake', 'assigned_employee_id' => 'neha', 'lead_id' => $openLeadId, 'kind' => 'follow_up', 'dedupe_key' => 't2', 'title' => 'T2', 'status' => 'open', 'due_at' => '2026-12-02 08:00:00.000000', 'completed_at' => null, 'created_at' => '2026-12-01 19:00:00.000000', 'updated_at' => '2026-12-01 19:00:00.000000'],
        ]);

        // Transfer Neha to another team AFTER calls happened; historical call attribution must stay on blr-intake!
        DB::table('employees')->where('id', 'neha')->update(['team_id' => 'blr-follow-up']);

        $this->signIn('anika');

        $res = $this->getJson('/api/v1/reports/dashboards/branch?from=2026-12-01&to=2026-12-03&branch_id=bengaluru')
            ->assertOk()
            ->json('data');

        $this->assertSame(2, $res['summary']['call_count']);
        $this->assertSame(1, $res['summary']['answered_calls']);
        $this->assertEquals(50.0, $res['summary']['answer_rate']);
        $this->assertSame(1, $res['summary']['missed_calls']);
        $this->assertEquals(50.0, $res['summary']['missed_call_rate']);
        $this->assertEquals(120.0, $res['summary']['average_talk_time_seconds']);
        $this->assertSame(2, $res['summary']['leads_created']);
        $this->assertSame(1, $res['summary']['lead_conversions']);
        $this->assertEquals(50.0, $res['summary']['conversion_rate']);
        $this->assertEquals(50.0, $res['summary']['follow_up_completion_rate']);
        $this->assertEquals(50.0, $res['summary']['disposition_completion_rate']);
        $this->assertEquals(23100.0, $res['summary']['first_response_time_seconds']);
        $this->assertSame(1, $res['summary']['lead_ageing']['open_leads']);

        // Midnight IST check: Call 2 at 18:45 UTC belongs to 2026-12-02 IST, NOT 2026-12-01!
        $dec1 = collect($res['series'])->firstWhere('bucket', '2026-12-01');
        $dec2 = collect($res['series'])->firstWhere('bucket', '2026-12-02');
        $this->assertSame(1, $dec1['call_count']);
        $this->assertSame(1, $dec2['call_count']);

        // Team breakdown confirms historical snapshot stayed in blr-intake despite Neha's transfer
        $teamRes = $this->getJson('/api/v1/reports/dashboards/team?from=2026-12-01&to=2026-12-03&branch_id=bengaluru')
            ->assertOk()
            ->json('data');
        $intakeRow = collect($teamRes['rows'])->firstWhere('dimension_id', 'blr-intake');
        $this->assertSame(2, $intakeRow['call_count']);

        // Campaign & Source dashboards reconcile identical totals
        $campRes = $this->getJson("/api/v1/reports/dashboards/campaign?from=2026-12-01&to=2026-12-03&campaign_id={$campaignId}")
            ->assertOk()->json('data');
        $this->assertSame(2, $campRes['summary']['call_count']);
        $this->assertSame(1, $campRes['summary']['lead_conversions']);

        $srcRes = $this->getJson("/api/v1/reports/dashboards/source?from=2026-12-01&to=2026-12-03&source_id={$sourceId}")
            ->assertOk()->json('data');
        $this->assertSame(2, $srcRes['summary']['call_count']);

        // Drill-down total matches summary call_count
        $drill = $this->getJson('/api/v1/reports/drill-down/calls?from=2026-12-01&to=2026-12-03&branch_id=bengaluru')
            ->assertOk();
        $this->assertSame(2, $drill->json('meta.total'));

        // Empty reporting period returns clean zeroed summary
        $empty = $this->getJson('/api/v1/reports/dashboards/employee?from=2025-01-01&to=2025-01-05')
            ->assertOk()->json('data');
        $this->assertSame(0, $empty['summary']['call_count']);
        $this->assertSame(0, $empty['summary']['lead_conversions']);
        $this->assertNull($empty['summary']['first_response_time_seconds']);

        // Timezone boundary change shifts 2026-12-01 18:45 UTC back into 2026-12-01 under UTC
        DB::table('organizations')->where('id', 'my-connect')->update(['timezone' => 'UTC']);
        $utcRes = $this->getJson('/api/v1/reports/dashboards/branch?from=2026-12-01&to=2026-12-01')
            ->assertOk()->json('data');
        $this->assertSame(2, $utcRes['summary']['call_count']);
    }
}
