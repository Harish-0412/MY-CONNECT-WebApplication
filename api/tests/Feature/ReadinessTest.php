<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config(['identity.require_mfa' => false]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function exotel(?array $numbers = null): void
    {
        config([
            'readiness.telephony.provider' => 'exotel',
            'readiness.telephony.exotel.subdomain' => 'sandbox.exotel.test',
            'readiness.telephony.exotel.account_sid' => 'account-1',
            'readiness.telephony.exotel.api_key' => 'key-1',
            'readiness.telephony.exotel.api_token' => 'token-1',
            'readiness.telephony.exotel.numbers' => $numbers ?? ['+91 80 4000 1234', '+91 80 4000 5678'],
        ]);
    }

    public function test_report_lists_secret_references_without_values(): void
    {
        $this->exotel();
        $this->signIn('anika');
        $response = $this->getJson('/api/v1/readiness')->assertOk();
        $keys = array_column($response->json('data.references'), 'key');

        $this->assertContains('deployment.gateway', $keys);
        $this->assertContains('telephony.provider', $keys);
        $this->assertContains('storage', $keys);
        $this->assertNull($response->json('data.latest_run'));
        $this->assertStringNotContainsString('token-1', $response->getContent());
        $this->assertStringNotContainsString('key-1', $response->getContent());

        $this->signIn('mira');
        $this->getJson('/api/v1/readiness')->assertForbidden();
    }

    public function test_live_run_keeps_evidence_and_blocks_on_provider_rejection(): void
    {
        $this->exotel();
        Http::fake([
            'sandbox.exotel.test/v1/Accounts/account-1' => Http::response(
                ['RestException' => ['Message' => 'Authentication failed for key-1']], 401
            ),
        ]);
        $this->signIn('anika');
        $run = $this->postJson('/api/v1/readiness/runs')->assertCreated()->json('data');

        $this->assertSame('blocked', $run['status']);
        $checks = collect($run['checks'])->keyBy('key');
        $this->assertSame('fail', $checks['telephony.account']['status']);
        $this->assertStringNotContainsString('key-1', $checks['telephony.account']['detail']);
        $this->assertSame('missing', $checks['deployment.gateway']['status']);
        $this->assertSame('missing', $checks['signoff.routing']['status']);
        $this->assertSame('pass', $checks['database']['status']);
        $this->assertSame('pass', $checks['storage.private']['status']);
        $this->assertNotNull($checks['telephony.account']['checked_at']);
        $this->assertSame(1, DB::table('readiness_runs')->count());
        $this->assertSame(8, DB::table('readiness_checks')->where('run_key', $run['id'])->count());
        $this->getJson('/api/v1/readiness')->assertOk()->assertJsonPath('data.latest_run.id', $run['id']);

        $this->signIn('arjun');
        $this->postJson('/api/v1/readiness/runs')->assertForbidden();
    }

    public function test_number_check_compares_the_account_register(): void
    {
        $this->exotel();
        Http::fake([
            'sandbox.exotel.test/v1/Accounts/account-1' => Http::response(['FriendlyName' => 'Sandbox', 'Type' => 'Trial']),
            'sandbox.exotel.test/v1/Accounts/account-1/IncomingPhoneNumbers*' => Http::response([
                'IncomingPhoneNumber' => [['PhoneNumber' => '08040001234']],
            ]),
        ]);
        $this->signIn('anika');
        $run = $this->postJson('/api/v1/readiness/runs')->assertCreated()->json('data');
        $checks = collect($run['checks'])->keyBy('key');

        $this->assertSame('pass', $checks['telephony.account']['status']);
        $this->assertSame('fail', $checks['telephony.numbers']['status']);
        $this->assertStringContainsString('5678', $checks['telephony.numbers']['detail']);
        $this->assertStringNotContainsString('4000 5678', $checks['telephony.numbers']['detail']);
    }

    public function test_approvals_change_the_sign_off_checks(): void
    {
        $this->signIn('anika');
        $this->postJson('/api/v1/readiness/approvals', ['scope' => 'routing', 'decision' => 'approved',
            'reference' => 'OPS-41', 'note' => 'Walked through both numbers.'])->assertCreated();
        $this->postJson('/api/v1/readiness/approvals', ['scope' => 'privacy', 'decision' => 'withdrawn',
            'reference' => 'OPS-42'])->assertCreated();

        $run = $this->postJson('/api/v1/readiness/runs')->assertCreated()->json('data');
        $checks = collect($run['checks'])->keyBy('key');
        $this->assertSame('pass', $checks['signoff.routing']['status']);
        $this->assertSame('fail', $checks['signoff.privacy']['status']);
        $this->assertStringContainsString('withdrawn', $checks['signoff.privacy']['detail']);

        $this->getJson('/api/v1/readiness')->assertOk()->assertJsonCount(2, 'data.approvals');
        $this->postJson('/api/v1/readiness/approvals', ['scope' => 'billing', 'decision' => 'approved',
            'reference' => 'OPS-43'])->assertUnprocessable();
        $this->postJson('/api/v1/readiness/approvals', ['scope' => 'routing', 'decision' => 'approved'])
            ->assertUnprocessable();

        $this->signIn('mira');
        $this->postJson('/api/v1/readiness/approvals', ['scope' => 'privacy', 'decision' => 'approved',
            'reference' => 'OPS-44'])->assertForbidden();
    }
}
