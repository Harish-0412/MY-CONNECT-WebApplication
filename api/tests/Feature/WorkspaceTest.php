<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public static function workspaces(): array
    {
        return [
            'organization' => ['anika', 'super_admin', ['anika', 'arjun', 'dev', 'isha', 'kabir', 'mira', 'neha', 'rohan', 'sana', 'tara', 'vihaan']],
            'branch' => ['mira', 'branch_admin', ['arjun', 'mira', 'neha', 'rohan', 'tara']],
            'other branch' => ['kabir', 'branch_admin', ['isha', 'kabir', 'sana', 'vihaan']],
            'team' => ['arjun', 'team_leader', ['arjun', 'neha', 'tara']],
            'own work' => ['neha', 'employee', ['neha']],
        ];
    }

    #[DataProvider('workspaces')]
    public function test_directory_uses_session_scope(string $employee, string $role, array $visible): void
    {
        $this->demoSession($employee);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.role', $role);
        $result = $this->getJson('/api/v1/workspace?branch_id=pune&role=super_admin')
            ->assertOk()->assertJsonPath('meta.total', count($visible));
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $this->assertEqualsCanonicalizing($visible, array_column($result->json('data'), 'employee_id'));
        $this->assertArrayNotHasKey('email', $result->json('data.0'));
        $this->assertArrayNotHasKey('phone', $result->json('data.0'));
    }

    public function test_unauthenticated_and_offboarded_requests_have_stable_error_codes(): void
    {
        $this->getJson('/api/v1/workspace')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->demoSession('tara');
        $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->getJson('/api/v1/workspace')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_directory_pagination_validation_and_empty_page(): void
    {
        $this->demoSession('mira');
        $this->getJson('/api/v1/workspace?page=-1')->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')->assertJsonStructure(['error' => ['fields' => ['page']]]);
        $this->getJson('/api/v1/workspace?page=2')->assertOk()->assertJsonPath('data', [])
            ->assertJsonPath('meta.page', 2)->assertJsonPath('meta.total', 5);
    }

    public function test_fixture_reseeds_and_fake_routing_cases_pass(): void
    {
        $this->seed();
        $this->assertDatabaseCount('users', 11);
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('branches', 2);
        $this->assertDatabaseCount('teams', 4);
        $this->assertDatabaseCount('employees', 11);
        $this->assertDatabaseCount('fixture_customers', 3);
        $this->assertSame(2, DB::table('fixture_customers')->where('phone', '+12025550101')->count());
        $this->artisan('phase0:fake-proof')->assertSuccessful();
    }

    public function test_staging_blocks_demo_even_when_configured(): void
    {
        $this->app->detectEnvironment(fn () => 'staging');
        $this->getJson('/api/v1/capabilities')->assertOk()->assertJsonPath('data.demo_sessions', false);
        $this->postJson('/api/v1/demo/session', ['employee_id' => 'anika'])
            ->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
    }

    private function demoSession(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.demo' => true]);
    }
}
