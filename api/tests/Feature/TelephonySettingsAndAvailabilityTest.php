<?php

namespace Tests\Feature;

use App\Models\User;
use App\Telephony\AvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TelephonySettingsAndAvailabilityTest extends TestCase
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
            'telephony.incoming_number' => '+918040000002',
            'telephony.outgoing_number' => '+918040000001',
            'telephony.webhook_secret' => 'test-webhook-secret',
        ]);
        DB::table('employees')->where('id', 'neha')->update([
            'endpoint' => Crypt::encryptString('+919800000001'),
            'manual_dial_enabled' => true,
        ]);
        DB::table('employees')->where('id', 'rohan')->update([
            'endpoint' => Crypt::encryptString('+919800000002'),
        ]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    public function test_only_super_admin_can_view_or_update_central_telephony_settings(): void
    {
        foreach (['mira', 'arjun', 'neha'] as $nonSuperAdmin) {
            $this->signIn($nonSuperAdmin);
            $this->getJson('/api/v1/telephony/settings')->assertStatus(403);
            $this->putJson('/api/v1/telephony/settings', [
                'provider' => 'fake',
                'incoming_number' => '+918040000099',
                'outgoing_number' => '+918040000098',
                'allow_manual_dial' => true,
                'account_max_concurrency' => 20,
                'reserved_inbound_headroom' => 4,
                'branch_max_concurrency' => 10,
                'employee_per_minute' => 4,
                'employee_daily_calls' => 120,
                'customer_daily_calls' => 3,
                'organization_daily_calls' => 5000,
                'enforce_contact_windows' => false,
                'contact_window_start' => 9,
                'contact_window_end' => 20,
                'reason' => 'Unauthorized check',
            ])->assertStatus(403);
        }

        $this->signIn('anika');
        $this->getJson('/api/v1/telephony/settings')
            ->assertOk()
            ->assertJsonPath('data.provider', 'fake')
            ->assertJsonPath('data.incoming_number', '+918040000002')
            ->assertJsonPath('data.outgoing_number', '+918040000001');
    }

    public function test_dual_number_and_headroom_validation_and_dynamic_quotas(): void
    {
        $this->signIn('anika');
        $initial = $this->getJson('/api/v1/telephony/settings')->assertOk()->json('data');

        // Reject identical incoming and outgoing central numbers
        $this->putJson('/api/v1/telephony/settings', [
            'provider' => 'fake',
            'incoming_number' => '+918040000055',
            'outgoing_number' => '918040000055',
            'allow_manual_dial' => true,
            'account_max_concurrency' => 10,
            'reserved_inbound_headroom' => 2,
            'branch_max_concurrency' => 8,
            'employee_per_minute' => 4,
            'employee_daily_calls' => 100,
            'customer_daily_calls' => 3,
            'organization_daily_calls' => 1000,
            'enforce_contact_windows' => false,
            'contact_window_start' => 9,
            'contact_window_end' => 20,
            'revision' => $initial['revision'],
            'reason' => 'Duplicate number test',
        ])->assertStatus(422);

        // Reject headroom >= account concurrency
        $this->putJson('/api/v1/telephony/settings', [
            'provider' => 'fake',
            'incoming_number' => '+918040000055',
            'outgoing_number' => '+918040000056',
            'allow_manual_dial' => true,
            'account_max_concurrency' => 5,
            'reserved_inbound_headroom' => 5,
            'branch_max_concurrency' => 5,
            'employee_per_minute' => 4,
            'employee_daily_calls' => 100,
            'customer_daily_calls' => 3,
            'organization_daily_calls' => 1000,
            'enforce_contact_windows' => false,
            'contact_window_start' => 9,
            'contact_window_end' => 20,
            'revision' => $initial['revision'],
            'reason' => 'Invalid headroom test',
        ])->assertStatus(422);

        // Persist valid dual numbers and live quotas
        $this->putJson('/api/v1/telephony/settings', [
            'provider' => 'fake',
            'incoming_number' => '+918040000055',
            'outgoing_number' => '+918040000056',
            'allow_manual_dial' => true,
            'account_max_concurrency' => 12,
            'reserved_inbound_headroom' => 4,
            'branch_max_concurrency' => 6,
            'employee_per_minute' => 5,
            'employee_daily_calls' => 42,
            'customer_daily_calls' => 2,
            'organization_daily_calls' => 900,
            'enforce_contact_windows' => false,
            'contact_window_start' => 9,
            'contact_window_end' => 20,
            'revision' => $initial['revision'],
            'reason' => 'Update central numbers and outbound ceiling',
        ])->assertOk()
            ->assertJsonPath('data.incoming_number', '+918040000055')
            ->assertJsonPath('data.outgoing_number', '+918040000056')
            ->assertJsonPath('data.limits.account_max_concurrency', 12)
            ->assertJsonPath('data.limits.reserved_inbound_headroom', 4);

        // Both central virtual numbers are protected from being used as an employee endpoint
        $this->signIn('neha');
        $this->putJson('/api/v1/telephony/endpoint', ['endpoint' => '+918040000055', 'country' => 'IN'])
            ->assertStatus(422);
        $this->putJson('/api/v1/telephony/endpoint', ['endpoint' => '+918040000056', 'country' => 'IN'])
            ->assertStatus(422);

        // Dynamic quotas flow immediately into admission-context
        $this->getJson('/api/v1/telephony/admission-context')
            ->assertOk()
            ->assertJsonPath('data.employee_daily_limit', 42)
            ->assertJsonPath('data.account_outbound_capacity', 8)
            ->assertJsonPath('data.reserved_inbound_headroom', 4)
            ->assertJsonPath('data.incoming_number', '+918040000055')
            ->assertJsonPath('data.outgoing_number', '+918040000056')
            ->assertJsonPath('data.public_caller_id', '+918040000056');
    }

    public function test_employee_availability_auto_on_call_stale_heartbeat_and_snapshot_invalidation(): void
    {
        $this->signIn('neha');
        $orgId = DB::table('employees')->where('id', 'neha')->value('organization_id');

        // Manual toggle among valid statuses works; on_call cannot be set manually
        $this->putJson('/api/v1/telephony/availability', ['status' => 'on_call'])
            ->assertStatus(422);

        $this->putJson('/api/v1/telephony/availability', ['status' => 'available'])
            ->assertOk()
            ->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.on_call', false);

        // Overview caches the bounded routing snapshot
        $this->getJson('/api/v1/telephony/availability')
            ->assertOk()
            ->assertJsonPath('data.my_availability.status', 'available')
            ->assertJsonPath('data.traffic.incoming_number', '+918040000002')
            ->assertJsonPath('data.traffic.outgoing_number', '+918040000001');

        $this->assertNotNull(Cache::get("telephony:routing_snapshot:{$orgId}"));

        // Status change invalidates cached routing snapshot
        $this->putJson('/api/v1/telephony/availability', ['status' => 'break'])
            ->assertOk()
            ->assertJsonPath('data.status', 'break');
        $this->assertNull(Cache::get("telephony:routing_snapshot:{$orgId}"));

        // Back to available, then initiate call -> automatic on_call enforcement
        $this->putJson('/api/v1/telephony/availability', ['status' => 'available'])->assertOk();
        $this->postJson('/api/v1/telephony/calls', [
            'request_id' => (string) Str::uuid(),
            'destination' => '+919876543211',
            'country' => 'IN',
        ])->assertStatus(201);

        $this->getJson('/api/v1/telephony/availability')
            ->assertOk()
            ->assertJsonPath('data.my_availability.status', 'on_call')
            ->assertJsonPath('data.my_availability.on_call', true)
            ->assertJsonPath('data.traffic.active_outbound', 1);

        // Manual change while on an active call still reports on_call
        $this->putJson('/api/v1/telephony/availability', ['status' => 'available'])
            ->assertOk()
            ->assertJsonPath('data.status', 'on_call')
            ->assertJsonPath('data.on_call', true);

        // Supervisor can view roster in scope and stale heartbeat falls back to offline
        DB::table('employee_availability')->updateOrInsert(
            ['employee_id' => 'rohan'],
            [
                'organization_id' => $orgId,
                'branch_id' => 'bengaluru',
                'status' => 'available',
                'heartbeat_at' => now('UTC')->subMinutes(3)->format('Y-m-d H:i:s'),
                'updated_at' => now('UTC')->subMinutes(3)->format('Y-m-d H:i:s'),
            ]
        );
        app(AvailabilityService::class)->invalidateRoutingSnapshot($orgId);

        $this->signIn('mira');
        $roster = $this->getJson('/api/v1/telephony/availability')
            ->assertOk()
            ->json('data.roster');

        $nehaRow = collect($roster)->firstWhere('employee_id', 'neha');
        $rohanRow = collect($roster)->firstWhere('employee_id', 'rohan');

        $this->assertSame('on_call', $nehaRow['status']);
        $this->assertSame('offline', $rohanRow['status']);
        $this->assertTrue($rohanRow['stale']);
    }
}
