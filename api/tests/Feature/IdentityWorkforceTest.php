<?php

namespace Tests\Feature;

use App\Identity\EmployeeLifecycle;
use App\Identity\InvitationService;
use App\Models\User;
use App\Notifications\AccountLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class IdentityWorkforceTest extends TestCase
{
    use RefreshDatabase;

    public function test_invitation_email_identifies_the_member_role_and_scope(): void
    {
        Notification::fake();
        [$manager, $branch, $team] = $this->organization();
        $email = Str::lower(Str::random(12)).'@workspace.test';
        $created = app(EmployeeLifecycle::class)->invite($manager, [
            'name' => 'New teammate', 'email' => $email, 'role' => 'team_leader',
            'branch_id' => $branch, 'team_id' => $team,
        ]);
        $member = User::where('email', $email)->firstOrFail();

        Notification::assertSentTo($member, AccountLink::class, function (AccountLink $notification) use ($member, $created): bool {
            $message = $notification->toMail($member);
            $html = $message->render();

            return str_contains($html, 'Employee ID: <strong>'.$created['id'].'</strong>')
                && str_contains($html, 'Team Leader')
                && str_contains($html, 'Workspace: Workspace ')
                && str_contains($html, 'Branch: Branch ')
                && str_contains($html, 'Team: Team ')
                && str_contains($html, 'Assign leads to your people.')
                && str_contains($html, 'Plan shifts and escalation rules.')
                && str_contains($message->actionUrl, '/activate#token=');
        });

        $this->assertDatabaseHas('employees', ['id' => $created['id'], 'role' => 'team_leader',
            'branch_id' => $branch, 'team_id' => $team]);
    }

    public function test_each_member_gets_a_distinct_id_and_an_email_cannot_be_invited_twice(): void
    {
        Notification::fake();
        [$manager, $branch, $team] = $this->organization();
        $service = app(EmployeeLifecycle::class);
        $firstEmail = Str::lower(Str::random(12)).'@workspace.test';
        $first = $service->invite($manager, [
            'name' => 'First member', 'email' => $firstEmail, 'role' => 'employee',
            'branch_id' => $branch, 'team_id' => $team,
        ]);
        $second = $service->invite($manager, [
            'name' => 'Second member', 'email' => Str::lower(Str::random(12)).'@workspace.test',
            'role' => 'team_leader', 'branch_id' => $branch, 'team_id' => $team,
        ]);
        $this->assertNotSame($first['id'], $second['id']);

        $this->expectException(ValidationException::class);
        $service->invite($manager, [
            'name' => 'Duplicate member', 'email' => $firstEmail, 'role' => 'employee',
            'branch_id' => $branch, 'team_id' => $team,
        ]);
    }

    public function test_replaced_expired_and_used_invitation_links_are_rejected(): void
    {
        config(['queue.default' => 'database']);
        [$manager, $branch, $team] = $this->organization();
        $id = app(EmployeeLifecycle::class)->invite($manager, [
            'name' => 'Onboarding '.Str::random(8), 'email' => Str::lower(Str::random(12)).'@workspace.test',
            'role' => 'employee', 'branch_id' => $branch, 'team_id' => $team,
        ])['id'];
        $initial = DB::table('employee_invitations')->where('employee_id', $id)->value('token_digest');
        app(EmployeeLifecycle::class)->resend($manager, $id);
        $this->assertNotSame($initial, DB::table('employee_invitations')->where('employee_id', $id)->value('token_digest'));

        $token = bin2hex(random_bytes(32));
        DB::table('employee_invitations')->where('employee_id', $id)->update([
            'token_digest' => hash('sha256', $token), 'expires_at' => now('UTC')->subMinute(),
        ]);
        $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/identity/accept-invitation', [
            'token' => $token, 'password' => 'Test-'.Str::random(24), 'password_confirmation' => 'different',
        ])->assertUnprocessable();
        $password = 'Test-'.Str::random(24);
        $this->postJson('/api/v1/identity/accept-invitation', [
            'token' => $token, 'password' => $password, 'password_confirmation' => $password,
        ])->assertUnprocessable()->assertJsonValidationErrors('token', 'error.fields');
        DB::table('employee_invitations')->where('employee_id', $id)->update(['expires_at' => now('UTC')->addMinute()]);
        app(InvitationService::class)->accept($token, $password);
        $this->expectException(ValidationException::class);
        app(InvitationService::class)->accept($token, $password);
    }

    public function test_configured_extensions_and_encrypted_endpoints_survive_deactivation(): void
    {
        config(['queue.default' => 'database', 'identity.extension_start' => 76115, 'identity.extension_end' => 76120]);
        [$manager, $branch, $team] = $this->organization();
        $service = app(EmployeeLifecycle::class);
        $data = ['name' => 'Operator '.Str::random(8), 'role' => 'employee',
            'branch_id' => $branch, 'team_id' => $team, 'endpoint' => '+12025550155'];
        $id = $service->invite($manager, $data + ['email' => Str::lower(Str::random(12)).'@workspace.test'])['id'];
        $employee = DB::table('employees')->find($id);
        $this->assertSame('76115', $employee->extension);
        $this->assertNotSame($data['endpoint'], $employee->endpoint);
        $this->assertSame($data['endpoint'], Crypt::decryptString($employee->endpoint));
        $service->deactivate($manager, $id, 1, 'Closing the temporary placement');
        $this->assertNotNull(DB::table('extension_reservations')->where('extension', '76115')->value('retired_at'));
        $this->assertNotNull(DB::table('employee_memberships')->where('employee_id', $id)->value('ended_at'));
        $next = $service->invite($manager, $data + ['email' => Str::lower(Str::random(12)).'@workspace.test'])['id'];
        $this->assertSame('76116', DB::table('employees')->find($next)->extension);
    }

    public function test_invitation_link_uses_frontend_origin_and_explains_duplicate_emails(): void
    {
        Notification::fake();
        config(['sanctum.stateful' => array_merge(config('sanctum.stateful', []), ['my-connect-web.vercel.app'])]);
        [$manager, $branch, $team] = $this->organization();
        $manager->forceFill(['email_verified_at' => now(), 'mfa_confirmed_at' => now()])->save();
        $email = Str::lower(Str::random(12)).'@workspace.test';

        $this->actingAs($manager)
            ->withHeader('Origin', 'https://my-connect-web.vercel.app')
            ->withSession(['identity.version' => $manager->session_version, 'identity.mfa' => true])
            ->postJson('/api/v1/workforce/employees', [
                'name' => 'Samiksha',
                'email' => $email,
                'role' => 'employee',
                'branch_id' => $branch,
                'team_id' => $team,
            ])
            ->assertCreated();

        $member = User::where('email', $email)->firstOrFail();
        Notification::assertSentTo($member, AccountLink::class, fn (AccountLink $n) => str_starts_with(
            $n->toMail($member)->actionUrl,
            'https://my-connect-web.vercel.app/activate#token='
        ));

        $this->actingAs($manager)
            ->withHeader('Origin', 'https://my-connect-web.vercel.app')
            ->withSession(['identity.version' => $manager->session_version, 'identity.mfa' => true])
            ->postJson('/api/v1/workforce/employees', [
                'name' => 'Samiksha',
                'email' => $email,
                'role' => 'employee',
                'branch_id' => $branch,
                'team_id' => $team,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', 'This email already has a pending invitation. Open the member in Employee management and click Resend invitation.');
    }

    private function organization(): array
    {
        $org = (string) Str::ulid();
        $branch = (string) Str::ulid();
        $team = (string) Str::ulid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Workspace '.Str::random(8), 'timezone' => 'UTC']);
        DB::table('branches')->insert(['id' => $branch, 'name' => 'Branch '.Str::random(8), 'organization_id' => $org]);
        DB::table('teams')->insert(['id' => $team, 'name' => 'Team '.Str::random(8), 'branch_id' => $branch]);
        $manager = User::create(['name' => 'Manager '.Str::random(8),
            'email' => Str::lower(Str::random(12)).'@workspace.test', 'password' => Str::random(36)])->refresh();
        DB::table('employees')->insert(['id' => (string) Str::ulid(), 'user_id' => $manager->id,
            'organization_id' => $org, 'branch_id' => $branch, 'role' => 'branch_admin', 'active' => true]);

        return [$manager, $branch, $team];
    }
}
