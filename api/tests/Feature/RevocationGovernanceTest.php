<?php

namespace Tests\Feature;

use App\Identity\EmployeeLifecycle;
use App\Identity\PrivilegedAudit;
use App\Identity\WorkforceEvents;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RevocationGovernanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_offboarding_writes_one_durable_event_and_audit_in_the_same_transaction(): void
    {
        config(['queue.default' => 'database']);
        [$actor, $admin] = $this->administrator();
        $branch = (string) Str::ulid();
        $team = (string) Str::ulid();
        DB::table('branches')->insert(['id' => $branch, 'organization_id' => $admin->organization_id, 'name' => 'Branch']);
        DB::table('teams')->insert(['id' => $team, 'branch_id' => $branch, 'name' => 'Team']);
        $id = app(EmployeeLifecycle::class)->invite($actor, [
            'name' => 'Employee', 'email' => $this->email(), 'role' => 'employee', 'branch_id' => $branch, 'team_id' => $team,
        ])['id'];
        $reason = 'Temporary assignment concluded';
        $this->signIn($actor)->postJson("/api/v1/workforce/employees/{$id}/deactivate", ['revision' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('workforce_events', 0);
        $this->assertDatabaseHas('employees', ['id' => $id, 'active' => true]);
        $this->postJson("/api/v1/workforce/employees/{$id}/deactivate", ['revision' => 1, 'reason' => $reason])->assertNoContent();
        $this->postJson("/api/v1/workforce/employees/{$id}/deactivate", ['revision' => 1, 'reason' => $reason])->assertConflict();

        $event = DB::table('workforce_events')->where('employee_id', $id)->sole();
        $this->assertSame(WorkforceEvents::OFFBOARDED, $event->type);
        $this->assertNotEmpty($event->event_key);
        $this->assertSame($branch, $event->previous_branch_id);
        $this->assertNull($event->next_branch_id);
        $payload = json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($admin->id, $payload['actor_employee_id']);
        $this->assertFalse($payload['active']);
        $this->assertDatabaseHas('employees', ['id' => $id, 'active' => false]);
        $this->assertDatabaseHas('privileged_audit', [
            'actor_employee_id' => $admin->id, 'target_employee_id' => $id, 'organization_id' => $admin->organization_id,
            'branch_id' => $branch, 'team_id' => $team, 'action' => 'employee.deactivated', 'reason' => $reason,
        ]);
        $rollback = new \RuntimeException('Simulated transaction failure');
        $other = app(EmployeeLifecycle::class)->invite($actor, [
            'name' => 'Another employee', 'email' => $this->email(), 'role' => 'employee', 'branch_id' => $branch, 'team_id' => $team,
        ])['id'];
        try {
            DB::transaction(function () use ($actor, $other, $rollback): never {
                app(EmployeeLifecycle::class)->deactivate($actor, $other, 1, 'Never committed');
                throw $rollback;
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame($rollback, $exception);
        }
        $this->assertDatabaseCount('workforce_events', 1);
        $this->assertDatabaseHas('employees', ['id' => $other, 'active' => true]);
        $this->assertDatabaseMissing('privileged_audit', ['target_employee_id' => $other, 'action' => 'employee.deactivated']);
    }

    public function test_an_unenrolled_admin_cannot_satisfy_last_admin_protection_and_audit_is_tenant_scoped(): void
    {
        config(['queue.default' => 'database']);
        [$actor, $admin] = $this->administrator();
        [$elsewhere, $otherAdmin] = $this->administrator();
        app(PrivilegedAudit::class)->record($otherAdmin, $otherAdmin, 'administrator.mfa_enrolled', 'Other organization');

        $this->signIn($actor)->postJson('/api/v1/governance/administrators', [
            'name' => 'Unenrolled administrator', 'email' => $this->email(), 'reason' => 'Add a second operator',
        ])->assertCreated();
        $this->postJson("/api/v1/governance/administrators/{$admin->id}/deactivate", [
            'revision' => 1, 'reason' => 'Retirement request',
        ])->assertConflict()->assertJsonPath('error.code', 'LAST_ACTIVE_SUPER_ADMIN');
        $this->postJson("/api/v1/governance/administrators/{$otherAdmin->id}/deactivate", [
            'revision' => 1, 'reason' => 'Out of scope',
        ])->assertNotFound();
        $this->getJson('/api/v1/governance/audit')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action', 'super_admin.invited')
            ->assertJsonPath('data.0.scope.organization_id', $admin->organization_id);
        $this->signIn($elsewhere)->getJson('/api/v1/governance/audit')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.scope.organization_id', $otherAdmin->organization_id);
    }

    private function administrator(): array
    {
        $organization = (string) Str::ulid();
        DB::table('organizations')->insert(['id' => $organization, 'name' => 'Organization', 'timezone' => 'UTC']);
        $user = User::create(['name' => 'Administrator', 'email' => $this->email(), 'password' => Str::random(32)]);
        $user->forceFill(['email_verified_at' => now('UTC'), 'mfa_confirmed_at' => now('UTC')])->save();
        $employee = (object) [
            'id' => (string) Str::ulid(), 'user_id' => $user->id, 'organization_id' => $organization,
            'role' => 'super_admin', 'active' => true, 'branch_id' => null, 'team_id' => null,
        ];
        DB::table('employees')->insert((array) $employee);

        return [$user->refresh(), $employee];
    }

    private function signIn(User $user): self
    {
        return $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function email(): string
    {
        return Str::lower(Str::random(16)).'@workspace.test';
    }
}
