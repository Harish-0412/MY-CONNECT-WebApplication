<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReportingAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now()]);
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        DB::table('call_sessions')->insert([
            [
                'id' => (string) Str::ulid(),
                'organization_id' => 'my-connect',
                'branch_id' => 'bengaluru',
                'team_id' => 'blr-intake',
                'employee_id' => 'neha',
                'direction' => 'outbound',
                'purpose' => 'manual',
                'provider' => 'fake',
                'provider_account_key' => 'fake',
                'request_id' => (string) Str::uuid(),
                'state' => 'terminal',
                'terminal_outcome' => 'completed',
                'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ],
            [
                'id' => (string) Str::ulid(),
                'organization_id' => 'my-connect',
                'branch_id' => 'pune',
                'team_id' => 'pun-intake',
                'employee_id' => 'sana',
                'direction' => 'outbound',
                'purpose' => 'manual',
                'provider' => 'fake',
                'provider_account_key' => 'fake',
                'request_id' => (string) Str::uuid(),
                'state' => 'terminal',
                'terminal_outcome' => 'completed',
                'requested_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ],
        ]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version]);
    }

    public function test_role_isolation_is_enforced_on_direct_api_calls(): void
    {
        // Unauthenticated -> 401
        $this->getJson('/api/v1/reports/dashboards/branch')->assertUnauthorized();

        // Super Admin (Anika) -> sees org-wide (2 calls across Bengaluru & Pune)
        $this->signIn('anika');
        $this->getJson('/api/v1/reports/dashboards/branch')->assertOk()->assertJsonPath('data.summary.call_count', 2);

        // Branch Admin (Mira, Bengaluru) -> sees Bengaluru (1), 403 on Pune, 403 on reconciliation/billing
        $this->signIn('mira');
        $this->getJson('/api/v1/reports/dashboards/branch')->assertOk()->assertJsonPath('data.summary.call_count', 1);
        $this->getJson('/api/v1/reports/dashboards/branch?branch_id=pune')->assertForbidden();
        $this->getJson('/api/v1/reports/reconciliation/usage')->assertForbidden();
        $this->getJson('/api/v1/reports/reconciliation/billing')->assertForbidden();

        // Team Leader (Arjun, blr-intake) -> sees own team (1), 403 on unassigned team (blr-follow-up) or other branch
        $this->signIn('arjun');
        $this->getJson('/api/v1/reports/dashboards/team')->assertOk()->assertJsonPath('data.summary.call_count', 1);
        $this->getJson('/api/v1/reports/dashboards/team?team_id=blr-follow-up')->assertForbidden();
        $this->getJson('/api/v1/reports/dashboards/branch?branch_id=pune')->assertForbidden();

        // Employee (Neha) -> 403 on branch & team dashboards, 403 on Rohan's employee report, sees own (1)
        $this->signIn('neha');
        $this->getJson('/api/v1/reports/dashboards/branch')->assertForbidden();
        $this->getJson('/api/v1/reports/dashboards/team')->assertForbidden();
        $this->getJson('/api/v1/reports/dashboards/employee?employee_id=rohan')->assertForbidden();
        $this->getJson('/api/v1/reports/dashboards/employee')->assertOk()->assertJsonPath('data.summary.call_count', 1);

        // Export scope cannot be expanded by Employee, and download rechecks permissions
        $this->postJson('/api/v1/reports/exports', [
            'dashboard_type' => 'branch',
            'format' => 'csv',
        ])->assertForbidden();

        $exportId = $this->postJson('/api/v1/reports/exports', [
            'dashboard_type' => 'employee',
            'format' => 'csv',
        ])->assertStatus(202)->json('data.id');

        // Another employee (Rohan) cannot view or download Neha's export
        $this->signIn('rohan');
        $this->getJson("/api/v1/reports/exports/{$exportId}")->assertForbidden();
        $this->get("/api/v1/reports/exports/{$exportId}/download")->assertForbidden();

        // Neha can download her own export
        $this->signIn('neha');
        $this->get("/api/v1/reports/exports/{$exportId}/download")->assertOk();
    }
}
