<?php

namespace Tests\Feature;

use App\Models\User;
use App\Reporting\RollupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReportingRollupAndReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now()]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version]);
    }

    public function test_rollups_are_idempotent_snapshots_are_immutable_and_late_corrections_rebuild(): void
    {
        $callId = (string) Str::ulid();
        DB::table('call_sessions')->insert([
            'id' => $callId,
            'organization_id' => 'my-connect',
            'branch_id' => 'bengaluru',
            'team_id' => 'blr-intake',
            'employee_id' => 'neha',
            'direction' => 'outbound',
            'purpose' => 'manual',
            'provider' => 'exotel',
            'provider_account_key' => 'exo-acct-1',
            'provider_call_id' => 'exo-100',
            'request_id' => (string) Str::uuid(),
            'state' => 'terminal',
            'terminal_outcome' => 'completed',
            'requested_at' => '2026-12-05 10:00:00.000000',
            'connected_at' => '2026-12-05 10:00:10.000000',
            'ended_at' => '2026-12-05 10:02:10.000000',
            'duration_seconds' => 120,
            'customer_duration_seconds' => 120,
            'created_at' => '2026-12-05 10:00:00.000000',
            'updated_at' => '2026-12-05 10:02:10.000000',
        ]);

        $rollups = app(RollupService::class);
        $rollups->rebuild('my-connect', '2026-12-05', '2026-12-05', 'both', 'anika', 'initial');
        $rollups->rebuild('my-connect', '2026-12-05', '2026-12-05', 'both', 'anika', 'retry');

        // Re-running must NOT double count
        $this->assertSame(1, (int) DB::table('report_rollup_daily')->where('organization_id', 'my-connect')->sum('call_count'));
        $this->assertSame(1, (int) DB::table('report_rollup_hourly')->where('organization_id', 'my-connect')->sum('call_count'));

        $this->signIn('anika');
        $snap1 = $this->postJson('/api/v1/reports/snapshots', [
            'snapshot_type' => 'daily',
            'from' => '2026-12-05',
            'to' => '2026-12-05',
            'reason' => 'EOD snapshot',
        ])->assertStatus(201)->json('data');

        // Late correction increases call duration from 120s to 180s
        DB::table('call_sessions')->where('id', $callId)->update(['customer_duration_seconds' => 180]);

        $this->postJson('/api/v1/reports/rollups/rebuild', [
            'from' => '2026-12-05',
            'to' => '2026-12-05',
            'granularity' => 'both',
            'reason' => 'Late provider duration update',
        ])->assertOk();

        $this->assertSame(180, (int) DB::table('report_rollup_daily')->where('organization_id', 'my-connect')->sum('customer_talk_seconds'));

        // Snapshot rev 1 remains immutable; rev 2 reflects corrected state
        $snap2 = $this->postJson('/api/v1/reports/snapshots', [
            'snapshot_type' => 'daily',
            'from' => '2026-12-05',
            'to' => '2026-12-05',
            'reason' => 'Post-correction snapshot',
        ])->assertStatus(201)->json('data');

        $this->assertSame(1, $snap1['revision']);
        $this->assertSame(2, $snap2['revision']);
        $this->assertNotSame($snap1['immutable_hash'], $snap2['immutable_hash']);
    }

    public function test_usage_and_billing_reconciliation_detect_mismatches_without_inventing_costs(): void
    {
        $this->signIn('anika');

        // Matched session (120s) and duration-mismatched session (60s internal vs 95s provider)
        DB::table('call_sessions')->insert([
            [
                'id' => (string) Str::ulid(),
                'organization_id' => 'my-connect',
                'branch_id' => 'bengaluru',
                'direction' => 'outbound',
                'purpose' => 'manual',
                'provider' => 'exotel',
                'provider_account_key' => 'exo-acct-1',
                'provider_call_id' => 'exo-match',
                'request_id' => (string) Str::uuid(),
                'state' => 'terminal',
                'terminal_outcome' => 'completed',
                'requested_at' => '2026-12-06 10:00:00.000000',
                'customer_duration_seconds' => 120,
                'created_at' => '2026-12-06 10:00:00.000000',
                'updated_at' => '2026-12-06 10:02:00.000000',
            ],
            [
                'id' => (string) Str::ulid(),
                'organization_id' => 'my-connect',
                'branch_id' => 'bengaluru',
                'direction' => 'outbound',
                'purpose' => 'manual',
                'provider' => 'exotel',
                'provider_account_key' => 'exo-acct-1',
                'provider_call_id' => 'exo-mismatch',
                'request_id' => (string) Str::uuid(),
                'state' => 'terminal',
                'terminal_outcome' => 'completed',
                'requested_at' => '2026-12-06 11:00:00.000000',
                'customer_duration_seconds' => 60,
                'created_at' => '2026-12-06 11:00:00.000000',
                'updated_at' => '2026-12-06 11:01:00.000000',
            ],
            [
                'id' => (string) Str::ulid(),
                'organization_id' => 'my-connect',
                'branch_id' => 'bengaluru',
                'direction' => 'outbound',
                'purpose' => 'manual',
                'provider' => 'exotel',
                'provider_account_key' => 'exo-acct-1',
                'provider_call_id' => 'exo-missing-prov',
                'request_id' => (string) Str::uuid(),
                'state' => 'terminal',
                'terminal_outcome' => 'completed',
                'requested_at' => '2026-12-06 12:00:00.000000',
                'customer_duration_seconds' => 30,
                'created_at' => '2026-12-06 12:00:00.000000',
                'updated_at' => '2026-12-06 12:00:30.000000',
            ],
        ]);

        // Ingest provider usage (note exo-match omits provider_cost -> MUST remain null; exo-orphan is missing_internal)
        $this->postJson('/api/v1/reports/reconciliation/usage/ingest', [
            'records' => [
                [
                    'provider' => 'exotel',
                    'provider_account_key' => 'exo-acct-1',
                    'provider_call_id' => 'exo-match',
                    'direction' => 'outbound',
                    'provider_status' => 'completed',
                    'usage_period_start' => '2026-12-06T10:00:00Z',
                    'usage_period_end' => '2026-12-06T10:02:00Z',
                    'duration_seconds' => 120,
                    'billable_duration_seconds' => 120,
                    'provider_cost' => null,
                ],
                [
                    'provider' => 'exotel',
                    'provider_account_key' => 'exo-acct-1',
                    'provider_call_id' => 'exo-mismatch',
                    'direction' => 'outbound',
                    'provider_status' => 'completed',
                    'usage_period_start' => '2026-12-06T11:00:00Z',
                    'usage_period_end' => '2026-12-06T11:01:35Z',
                    'duration_seconds' => 95,
                    'billable_duration_seconds' => 120,
                    'provider_cost' => 2.50,
                    'currency' => 'INR',
                ],
                [
                    'provider' => 'exotel',
                    'provider_account_key' => 'exo-acct-1',
                    'provider_call_id' => 'exo-orphan',
                    'direction' => 'outbound',
                    'provider_status' => 'completed',
                    'usage_period_start' => '2026-12-06T13:00:00Z',
                    'usage_period_end' => '2026-12-06T13:01:00Z',
                    'duration_seconds' => 60,
                ],
            ],
        ])->assertStatus(201);

        $recon = $this->postJson('/api/v1/reports/reconciliation/usage/run', [
            'from' => '2026-12-06',
            'to' => '2026-12-06',
        ])->assertOk()->json('data');

        $this->assertSame(1, $recon['counts']['matched']);
        $this->assertSame(1, $recon['counts']['duration_mismatch']);
        $this->assertSame(1, $recon['counts']['missing_provider']);
        $this->assertSame(1, $recon['counts']['missing_internal']);

        $matchRow = DB::table('usage_reconciliations')->where('provider_call_id', 'exo-match')->first();
        $this->assertNull($matchRow->provider_cost);

        // Save rate card & run billing reconciliation (estimated vs confirmed_provider)
        $this->postJson('/api/v1/reports/reconciliation/billing/rate-cards', [
            'provider' => 'exotel',
            'provider_account_key' => 'exo-acct-1',
            'usage_category' => 'outbound_voice',
            'rate_per_minute' => 1.0,
            'billing_unit_seconds' => 60,
            'currency' => 'INR',
            'effective_from' => '2026-12-01',
        ])->assertStatus(201);

        $billing = $this->postJson('/api/v1/reports/reconciliation/billing/run', [
            'billing_period_start' => '2026-12-06',
            'billing_period_end' => '2026-12-06',
            'provider' => 'exotel',
            'provider_account_key' => 'exo-acct-1',
            'usage_category' => 'outbound_voice',
            'provider_reported_amount' => 7.00,
        ])->assertStatus(201)->json('data');

        $this->assertSame('confirmed_provider', $billing['cost_basis']);
        $this->assertEquals(5.0, $billing['quantity']);
        $this->assertEquals(5.0, $billing['calculated_amount']);
        $this->assertEquals(7.0, $billing['provider_reported_amount']);
        $this->assertEquals(2.0, $billing['variance']);
        $this->assertSame('variance_flagged', $billing['status']);
    }
}
