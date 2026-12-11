<?php

namespace Tests\Feature;

use App\Identity\EmployeeLifecycle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FirebaseOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_administrator_can_create_a_workspace_and_first_branch_once(): void
    {
        $token = $this->token();
        $this->lookup($token, true);
        $this->withHeader('Origin', 'http://localhost');

        $this->postJson('/api/v1/identity/firebase/session', ['id_token' => $token])
            ->assertOk()->assertJsonPath('data.state', 'onboarding');
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/identity/register', $this->workspace($token))
            ->assertCreated()->assertJsonPath('data.state', 'authenticated');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.role', 'super_admin');
        $this->getJson('/api/v1/organization')
            ->assertOk()->assertJsonPath('data.organization.timezone', 'Asia/Kolkata')
            ->assertJsonPath('data.branches.0.name', 'Service desk');
        $this->postJson('/api/v1/identity/register', $this->workspace($token))->assertCreated();
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('branches', 1);
        $this->assertDatabaseHas('users', ['firebase_uid' => 'firebase-owner', 'email' => 'owner@example.test']);
    }

    public function test_account_lookup_and_email_verification_are_required_for_owner_registration(): void
    {
        $this->withHeader('Origin', 'http://localhost');
        $unverified = $this->token(verified: false);
        $forged = $this->token(email: 'forged@example.test');
        $foreign = $this->token(project: 'unrelated-project');
        $verified = $this->token();
        Http::fake(fn (Request $request) => match ($request->data()['idToken']) {
            $unverified => Http::response(['users' => [$this->account(false)]]),
            $verified => Http::response(['users' => [$this->account(true)]]),
            default => Http::response(['error' => ['message' => 'INVALID_ID_TOKEN']], 400),
        });

        $this->postJson('/api/v1/identity/register', $this->workspace($unverified))->assertForbidden();
        $this->postJson('/api/v1/identity/register', $this->workspace($forged))->assertUnauthorized();
        $this->postJson('/api/v1/identity/register', $this->workspace($foreign))->assertUnauthorized();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('organizations', 0);

        $this->postJson('/api/v1/identity/register', $this->workspace($verified))
            ->assertCreated()->assertJsonPath('data.state', 'authenticated');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.role', 'super_admin');
    }

    public function test_invitation_requires_verified_matching_email_and_preserves_its_assigned_role(): void
    {
        config(['identity.allow_legacy_activation' => false]);
        $workspace = 'existing-workspace';
        DB::table('organizations')->insert(['id' => $workspace, 'name' => 'Existing workspace', 'timezone' => 'UTC']);
        DB::table('branches')->insert(['id' => 'service', 'organization_id' => $workspace, 'name' => 'Service']);
        DB::transaction(fn () => app(EmployeeLifecycle::class)->createPending($workspace, 'Branch lead', 'owner@example.test', [
            'role' => 'branch_admin', 'branch_id' => 'service', 'team_id' => null,
        ]));
        $invitation = str_repeat('a', 64);
        DB::table('employee_invitations')->update(['token_digest' => hash('sha256', $invitation)]);
        $other = $this->token(email: 'other@example.test');
        $correct = $this->token();
        Http::fake(fn (Request $request) => Http::response(['users' => [
            $this->account(true, email: $request->data()['idToken'] === $other ? 'other@example.test' : 'owner@example.test'),
        ]]));
        $this->withHeader('Origin', 'http://localhost');

        $this->postJson('/api/v1/identity/accept-invitation', [
            'token' => $invitation, 'password' => 'local-password', 'password_confirmation' => 'local-password',
        ])->assertNotFound();
        $this->postJson('/api/v1/identity/firebase/accept-invitation', ['id_token' => $other, 'token' => $invitation])
            ->assertUnprocessable();
        $this->postJson('/api/v1/identity/firebase/accept-invitation', ['id_token' => $correct, 'token' => $invitation])
            ->assertOk()->assertJsonPath('data.state', 'authenticated');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.role', 'branch_admin');
        $this->assertDatabaseHas('employees', ['organization_id' => $workspace, 'role' => 'branch_admin', 'branch_id' => 'service']);
        $this->assertSame('firebase-owner', User::where('email', 'owner@example.test')->value('firebase_uid'));
    }

    private function workspace(string $token): array
    {
        return ['name' => 'Owner', 'organization' => 'Service workspace', 'branch' => 'Service desk',
            'timezone' => 'Asia/Kolkata', 'id_token' => $token];
    }

    private function token(bool $verified = true, ?string $project = null, string $email = 'owner@example.test'): string
    {
        $project ??= config('firebase.project_id');
        $claims = [
            'sub' => 'firebase-owner', 'email' => $email, 'email_verified' => $verified,
            'iss' => 'https://securetoken.google.com/'.$project, 'aud' => $project,
            'iat' => now()->subMinute()->timestamp, 'auth_time' => now()->subMinute()->timestamp,
            'exp' => now()->addHour()->timestamp,
        ];

        return 'header.'.rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=').'.signature';
    }

    private function account(bool $verified, string $email = 'owner@example.test'): array
    {
        return ['localId' => 'firebase-owner', 'email' => $email, 'emailVerified' => $verified];
    }

    private function lookup(string $token, bool $verified): void
    {
        Http::fake(fn (Request $request) => $request->data()['idToken'] === $token
            ? Http::response(['users' => [$this->account($verified)]]) : Http::response([], 400));
    }
}
