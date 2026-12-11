<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireIdentitySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrganizationWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        DB::table('organizations')->insert(['id' => 'elsewhere', 'name' => 'Other tenant', 'timezone' => 'UTC']);
        DB::table('branches')->insert(['id' => 'foreign-branch', 'organization_id' => 'elsewhere', 'name' => 'Remote']);
        DB::table('teams')->insert(['id' => 'foreign-team', 'branch_id' => 'foreign-branch', 'name' => 'Remote']);
        $foreign = User::factory()->create();
        DB::table('employees')->insert(['id' => 'foreign-person', 'organization_id' => 'elsewhere', 'user_id' => $foreign->id,
            'branch_id' => 'foreign-branch', 'team_id' => 'foreign-team', 'role' => 'employee', 'active' => true]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    public function test_role_dashboards_count_only_scoped_work_and_calls(): void
    {
        $now = now('UTC');
        foreach ([['neha', 'bengaluru', 'blr-intake'], ['rohan', 'bengaluru', 'blr-follow-up'], ['sana', 'pune', 'pun-intake']] as [$person, $branch, $team]) {
            DB::table('tasks')->insert([
                'id' => (string) Str::ulid(), 'organization_id' => 'my-connect', 'branch_id' => $branch,
                'team_id' => $team, 'assigned_employee_id' => $person, 'kind' => 'follow_up',
                'title' => 'Call '.$person, 'status' => 'open', 'due_at' => $now->copy()->subHour(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('call_sessions')->insert([
                'id' => (string) Str::ulid(), 'organization_id' => 'my-connect', 'branch_id' => $branch,
                'team_id' => $team, 'employee_id' => $person, 'direction' => 'outbound',
                'purpose' => 'lead_follow_up', 'provider' => 'fake', 'provider_account_key' => 'test',
                'request_id' => (string) Str::uuid(), 'state' => 'ringing', 'requested_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach ([['neha', 1, ['neha']], ['arjun', 1, ['neha']], ['mira', 2, ['neha', 'rohan']], ['anika', 3, ['neha', 'rohan', 'sana']]] as [$person, $count, $visible]) {
            $this->signIn($person);
            $response = $this->getJson('/api/v1/dashboard')->assertOk()
                ->assertJsonPath('data.operations.overdue_tasks', $count)
                ->assertJsonPath('data.operations.active_calls', $count)
                ->assertJsonCount($count, 'data.operations.tasks');
            $titles = array_column($response->json('data.operations.tasks'), 'title');
            $this->assertEqualsCanonicalizing(array_map(fn ($name) => 'Call '.$name, $visible), $titles);
        }
        DB::table('employees')->where('id', 'neha')->update([
            'restrictions' => json_encode(['denied_permissions' => ['telephony.read']]),
        ]);
        $this->signIn('neha');
        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.operations.overdue_tasks', 0)
            ->assertJsonPath('data.operations.active_calls', 0)
            ->assertJsonCount(0, 'data.operations.tasks');
    }

    // Each entry gives the Super Admin, Branch Admin, Team Leader and Employee response.
    // Mutation probes use missing targets or empty inputs so an authorized route reaches resource lookup or validation.
    private const ROUTES = [
        'POST identity/mfa/enrollment' => [403, 403, 403, 403],
        'POST identity/mfa/confirmation' => [403, 403, 403, 403],
        'GET me' => [200, 200, 200, 200],
        'GET dashboard' => [200, 200, 200, 200],
        'GET workspace' => [200, 200, 200, 200],
        'GET workspace/{employee}' => [404, 404, 404, 404],
        'GET crm/contacts' => [200, 200, 200, 200],
        'GET crm/contacts/{id}' => [404, 404, 404, 404],
        'GET crm/owners' => [422, 422, 403, 403],
        'POST crm/leads' => [422, 422, 403, 403],
        'GET crm/leads/{id}' => [404, 404, 404, 404],
        'PATCH crm/leads/{id}/attribution' => [404, 404, 403, 403],
        'POST crm/leads/{id}/notes' => [404, 404, 403, 403],
        'GET crm/imports' => [200, 200, 403, 403],
        'POST crm/imports' => [422, 422, 403, 403],
        'GET crm/imports/{id}' => [404, 404, 403, 403],
        'GET crm/imports/{id}/rows' => [404, 404, 403, 403],
        'GET crm/imports/{id}/errors' => [404, 404, 403, 403],
        'POST crm/imports/{id}/commit' => [404, 404, 403, 403],
        'GET crm/queues' => [200, 200, 200, 403],
        'GET crm/assignment-owners' => [422, 422, 422, 403],
        'POST crm/assignments' => [422, 422, 422, 403],
        'POST crm/assignments/round-robin' => [422, 422, 422, 403],
        'GET crm/leads/{id}/assignments' => [404, 404, 404, 403],
        'GET privacy/requests' => [200, 200, 403, 403],
        'POST privacy/requests' => [422, 422, 403, 403],
        'GET privacy/requests/{id}' => [404, 404, 403, 403],
        'PATCH privacy/requests/{id}' => [422, 422, 403, 403],
        'POST privacy/requests/{id}/fulfil' => [422, 422, 403, 403],
        'GET privacy/contacts/{contact}/preferences' => [404, 404, 403, 403],
        'PUT privacy/contacts/{contact}/preferences' => [422, 422, 403, 403],
        'GET crm/catalog' => [422, 422, 403, 403],
        'GET crm/catalog-settings' => [200, 200, 403, 403],
        'POST crm/catalog-settings' => [422, 422, 403, 403],
        'PATCH crm/catalog-settings/{id}' => [422, 422, 403, 403],
        'GET workforce/events' => [200, 200, 200, 200],
        'GET organization' => [200, 200, 200, 403],
        'PATCH organization' => [422, 403, 403, 403],
        'GET organization/bulk-setup/template' => [200, 403, 403, 403],
        'GET organization/bulk-setup' => [200, 403, 403, 403],
        'POST organization/bulk-setup' => [422, 403, 403, 403],
        'GET organization/bulk-setup/{id}' => [404, 403, 403, 403],
        'GET organization/bulk-setup/{id}/rows' => [404, 403, 403, 403],
        'POST organization/bulk-setup/{id}/commit' => [404, 403, 403, 403],
        'POST organization/{kind}' => [422, 422, 403, 403],
        'GET organization/{kind}/{id}' => [404, 404, 404, 403],
        'PATCH organization/{kind}/{id}' => [404, 404, 403, 403],
        'DELETE organization/{kind}/{id}' => [404, 404, 403, 403],
        'GET workforce/options' => [200, 200, 403, 403],
        'GET workforce/employees' => [200, 200, 403, 403],
        'POST workforce/employees' => [422, 422, 403, 403],
        'GET workforce/employees/{employee}' => [404, 404, 403, 403],
        'PATCH workforce/employees/{employee}' => [422, 422, 403, 403],
        'POST workforce/employees/{employee}/deactivate' => [422, 422, 403, 403],
        'POST workforce/employees/{employee}/resend' => [404, 404, 403, 403],
        'GET governance/administrators' => [200, 403, 403, 403],
        'POST governance/administrators' => [422, 403, 403, 403],
        'POST governance/administrators/{employee}/resend' => [422, 403, 403, 403],
        'POST governance/administrators/{employee}/deactivate' => [422, 403, 403, 403],
        'GET governance/audit' => [200, 403, 403, 403],
        'GET readiness' => [200, 403, 403, 403],
        'POST readiness/runs' => [201, 403, 403, 403],
        'POST readiness/approvals' => [422, 403, 403, 403],
        'GET telephony/settings' => [200, 403, 403, 403],
        'PUT telephony/settings' => [422, 403, 403, 403],
        'GET telephony/availability' => [200, 200, 200, 200],
        'PUT telephony/availability' => [422, 422, 422, 422],
        'GET telephony/admission-context' => [200, 200, 200, 200],
        'PUT telephony/endpoint' => [422, 422, 422, 422],
        'GET telephony/calls' => [200, 200, 200, 200],
        'POST telephony/calls' => [422, 422, 422, 422],
        'GET telephony/calls/{id}' => [404, 404, 404, 404],
        'POST telephony/calls/{id}/abort' => [404, 404, 404, 404],
        'DELETE telephony/calls/{id}' => [404, 404, 404, 404],
        'POST telephony/calls/{id}/events' => [422, 422, 422, 422],
        'POST telephony/calls/{id}/disposition' => [404, 404, 404, 404],
        'GET telephony/dispositions/pending' => [200, 200, 200, 200],
        'POST telephony/dispositions/{id}/correct' => [422, 422, 422, 403],
        'GET telephony/tasks' => [200, 200, 200, 200],
        'PATCH telephony/tasks/{id}' => [404, 404, 404, 404],
        'POST telephony/tasks/{id}/call' => [422, 422, 422, 422],
        'GET telephony/inbox' => [200, 403, 403, 403],
        'POST telephony/reconcile' => [200, 403, 403, 403],
        'GET notifications' => [200, 200, 200, 200],
        'GET notifications/sent' => [200, 200, 200, 200],
        'GET notifications/recipients' => [200, 200, 200, 200],
        'POST notifications/messages' => [422, 422, 422, 422],
        'GET notifications/threads/{threadKey}' => [404, 404, 404, 404],
        'GET notifications/unread-count' => [200, 200, 200, 200],
        'GET notifications/fcm/config' => [200, 200, 200, 200],
        'POST notifications/fcm/tokens' => [422, 422, 422, 422],
        'DELETE notifications/fcm/tokens' => [200, 200, 200, 200],
        'GET notifications/{id}' => [404, 404, 404, 404],
        'PATCH notifications/{id}/read' => [404, 404, 404, 404],
        'PATCH notifications/{id}/acknowledge' => [404, 404, 404, 404],
        'POST notifications/{id}/cancel' => [422, 422, 422, 422],
        'GET notifications/{id}/delivery-status' => [404, 404, 404, 404],
        'GET schedules' => [200, 200, 200, 200],
        'POST schedules' => [422, 422, 422, 403],
        'GET schedules/calendar' => [200, 200, 200, 200],
        'GET schedules/context' => [200, 200, 200, 200],
        'GET schedules/recipients' => [200, 200, 200, 403],
        'GET schedules/upcoming' => [200, 200, 200, 200],
        'GET schedules/{id}' => [404, 404, 404, 404],
        'PATCH schedules/{id}' => [404, 404, 404, 403],
        'GET workflow/delivery-status' => [200, 200, 403, 403],
        'POST workflow/delivery-recovery' => [422, 422, 403, 403],
        'GET workflow/release-proof' => [200, 403, 403, 403],
        'POST workflow/release-proof' => [422, 403, 403, 403],
        'GET workflow/policies' => [200, 200, 403, 403],
        'PUT workflow/policies' => [422, 422, 403, 403],
        'GET workflow/tasks' => [200, 200, 200, 200],
    ];

    private const SESSION_ENTRY_POINTS = [
        'GET capabilities', 'POST demo/session', 'DELETE session', 'POST identity/login',
        'POST identity/register', 'POST identity/mfa/challenge', 'POST identity/accept-invitation',
        'POST identity/firebase/session', 'POST identity/firebase/accept-invitation',
        'POST identity/forgot-password', 'POST identity/reset-password',
        'GET telephony/webhooks/{provider}', 'POST telephony/webhooks/{provider}',
    ];

    public static function actors(): array
    {
        return [['anika', 0], ['mira', 1], ['arjun', 2], ['neha', 3], [null, 4], ['tara', 5]];
    }

    #[DataProvider('actors')]
    public function test_protected_route_inventory(?string $actor, int $column): void
    {
        $inventory = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $key = $method.' '.substr($route->uri(), strlen('api/v1/'));
                if (in_array($key, self::SESSION_ENTRY_POINTS, true)) {
                    continue;
                }
                $this->assertContains('auth:sanctum', $route->gatherMiddleware(), $key);
                $this->assertTrue(collect($route->gatherMiddleware())->contains(fn ($middleware) => str_starts_with($middleware, RequireIdentitySession::class)), $key);
                $inventory[] = $key;
            }
        }
        $this->assertEqualsCanonicalizing(array_keys(self::ROUTES), $inventory);
        if ($actor) {
            $this->signIn($actor);
        }
        foreach (self::ROUTES as $route => $statuses) {
            [$method, $path] = explode(' ', $route, 2);
            $path = strtr($path, ['{employee}' => 'missing', '{kind}' => 'teams', '{id}' => 'missing', '{contact}' => 'missing', '{threadKey}' => 'missing']);
            $response = $this->json($method, '/api/v1/'.$path);
            $this->assertSame($statuses[$column] ?? ($actor === null ? 401 : 403), $response->getStatusCode(), $route);
        }
    }

    public static function scopes(): array
    {
        return [
            ['anika', ['bengaluru', 'pune'], ['blr-intake', 'blr-follow-up', 'pun-intake', 'pun-follow-up'], ['neha', 'rohan', 'sana']],
            ['mira', ['bengaluru'], ['blr-intake', 'blr-follow-up'], ['neha', 'rohan']],
            ['arjun', ['bengaluru'], ['blr-intake'], ['neha']],
            ['neha', [], [], ['neha']],
        ];
    }

    #[DataProvider('scopes')]
    public function test_lists_and_direct_reads_share_the_same_boundaries(string $actor, array $branches, array $teams, array $visible): void
    {
        $this->signIn($actor);
        foreach (['blr-intake' => 'bengaluru', 'blr-follow-up' => 'bengaluru', 'pun-intake' => 'pune', 'foreign-team' => 'foreign-branch'] as $team => $branch) {
            DB::table('departments')->insert(['id' => $team.'-dept', 'branch_id' => $branch, 'name' => 'Department']);
            DB::table('teams')->where('id', $team)->update(['department_id' => $team.'-dept']);
        }
        if ($branches) {
            $tree = $this->getJson('/api/v1/organization')->assertOk()->json('data');
            $this->assertEqualsCanonicalizing($branches, array_column($tree['branches'], 'id'));
            $this->assertEqualsCanonicalizing($teams, array_column($tree['teams'], 'id'));
            $departments = array_map(fn ($id) => $id.'-dept', array_diff($teams, ['pun-follow-up']));
            $this->assertEqualsCanonicalizing($departments, array_column($tree['departments'], 'id'));
            foreach (['blr-intake', 'blr-follow-up', 'pun-intake', 'foreign-team'] as $id) {
                $status = in_array($id, $teams, true) ? 200 : 404;
                $this->getJson('/api/v1/organization/teams/'.$id)->assertStatus($status);
                $this->getJson('/api/v1/organization/departments/'.$id.'-dept')->assertStatus($status);
            }
            $this->getJson('/api/v1/organization/branches/foreign-branch')->assertNotFound();
        }
        $directory = array_column($this->getJson('/api/v1/workspace')->assertOk()->json('data'), 'employee_id');
        foreach (['neha', 'rohan', 'sana', 'foreign-person'] as $id) {
            $allowed = in_array($id, $visible, true);
            $this->assertSame($allowed, in_array($id, $directory, true));
            $this->getJson('/api/v1/workspace/'.$id)->assertStatus($allowed ? 200 : 404)->assertJsonMissingPath('data.endpoint');
        }
    }

    public function test_structure_crud_and_history_protection(): void
    {
        $this->signIn('anika');
        $root = '/api/v1/organization';
        $reason = ['reason' => 'Reorganize customer support'];
        $this->patchJson($root, $reason + ['name' => 'Operations', 'timezone' => 'Asia/Kolkata', 'revision' => 1])->assertNoContent();
        $this->patchJson($root, $reason + ['name' => 'Stale', 'timezone' => 'UTC', 'revision' => 1])->assertConflict();
        $branch = $this->postJson($root.'/branches', $reason + ['name' => 'North'])->assertCreated()->json('data.id');
        $department = $this->postJson($root.'/departments', $reason + ['branch_id' => $branch, 'name' => 'Care'])->assertCreated()->json('data.id');
        $this->postJson($root.'/teams', $reason + ['branch_id' => 'pune', 'name' => 'Mismatch', 'department_id' => $department])->assertUnprocessable();
        $team = $this->postJson($root.'/teams', $reason + ['branch_id' => $branch, 'department_id' => $department, 'name' => 'Help'])->assertCreated()->json('data.id');
        $this->patchJson($root.'/teams/'.$team, $reason + ['revision' => 1, 'name' => 'Help desk'])->assertNoContent();
        $this->getJson($root.'/teams/'.$team)->assertOk()->assertJsonPath('data.department_id', $department);
        $this->deleteJson($root.'/departments/'.$department, ['revision' => 1] + $reason)->assertConflict()->assertJsonPath('error.code', 'STRUCTURE_IN_USE');
        $this->deleteJson($root.'/teams/'.$team, ['revision' => 1] + $reason)->assertConflict()->assertJsonPath('error.code', 'CONFLICT');
        $this->deleteJson($root.'/teams/'.$team, ['revision' => 2] + $reason)->assertNoContent();
        $this->deleteJson($root.'/departments/'.$department, ['revision' => 1] + $reason)->assertNoContent();
        $this->deleteJson($root.'/branches/'.$branch, ['revision' => 1] + $reason)->assertNoContent();
        $this->getJson($root.'/branches/'.$branch)->assertNotFound();
        $this->getJson('/api/v1/governance/audit')->assertOk()->assertJsonPath('data.0.target_id', $branch)
            ->assertJsonPath('data.0.target_employee_id', null)->assertJsonPath('data.0.reason', $reason['reason']);
        $this->signIn('mira');
        $this->postJson($root.'/branches', ['name' => 'Denied'] + $reason)->assertForbidden();
        $this->patchJson($root.'/branches/bengaluru', ['name' => 'Denied', 'revision' => 1] + $reason)->assertForbidden();
        $this->postJson($root.'/departments', ['branch_id' => 'pune', 'name' => 'Denied'] + $reason)->assertNotFound();
        $this->patchJson($root.'/teams/foreign-team', ['name' => 'Denied', 'revision' => 1] + $reason)->assertNotFound();
        $this->postJson($root.'/teams', ['branch_id' => 'bengaluru', 'name' => 'Intake'] + $reason)->assertUnprocessable();
        $archived = $this->postJson($root.'/teams', ['branch_id' => 'bengaluru', 'name' => 'Historic team'] + $reason)->assertCreated()->json('data.id');
        DB::table('employee_memberships')->insert(['employee_id' => 'neha', 'team_id' => $archived, 'branch_id' => 'bengaluru',
            'role' => 'employee', 'started_at' => now()->subDay(), 'ended_at' => now()]);
        $this->deleteJson($root.'/teams/'.$archived, ['revision' => 1] + $reason)->assertConflict()->assertJsonPath('error.code', 'STRUCTURE_IN_USE');
        $this->getJson('/api/v1/workforce/employees/neha')->assertOk()->assertJsonFragment(['team_id' => $archived]);
    }

    public function test_operator_can_cancel_only_an_unused_organization_bootstrap(): void
    {
        config(['queue.default' => 'database']);
        $this->artisan('workforce:bootstrap', ['organization' => 'Temporary', 'timezone' => 'UTC',
            'name' => 'First administrator', 'email' => 'first@example.test'])->assertSuccessful();
        $id = DB::table('organizations')->where('name', 'Temporary')->sole()->id;
        $this->artisan('workforce:cancel-bootstrap', ['organization_id' => 'my-connect', 'reason' => 'Incorrect tenant'])->assertFailed();
        $this->artisan('workforce:cancel-bootstrap', ['organization_id' => $id, 'reason' => 'Provisioning cancelled'])->assertSuccessful();
        $this->assertDatabaseMissing('organizations', ['id' => $id]);
        $this->assertDatabaseMissing('users', ['email' => 'first@example.test']);
        $this->assertDatabaseHas('privileged_audit', ['structure_id' => $id, 'action' => 'organization.bootstrap_cancelled']);
        $this->assertDatabaseHas('organizations', ['id' => 'my-connect']);
        $this->artisan('workforce:bootstrap', ['organization' => 'Activated', 'timezone' => 'UTC',
            'name' => 'Another administrator', 'email' => 'activated@example.test'])->assertSuccessful();
        $active = DB::table('organizations')->where('name', 'Activated')->sole()->id;
        User::where('email', 'activated@example.test')->update(['email_verified_at' => now()]);
        $this->artisan('workforce:cancel-bootstrap', ['organization_id' => $active, 'reason' => 'Already activated'])->assertFailed();
        $this->assertDatabaseHas('organizations', ['id' => $active]);
    }

    public function test_role_dashboard_breakdowns_and_alerts_are_strictly_scoped_per_role(): void
    {
        $now = now('UTC');
        foreach ([['bengaluru', 'blr-pr'], ['pune', 'pun-pr']] as [$branch, $id]) {
            DB::table('crm_privacy_requests')->insert([
                'id' => $id, 'organization_id' => 'my-connect', 'branch_id' => $branch,
                'reference' => 'PR-'.$id, 'kind' => 'opt_out', 'channel' => 'call',
                'status' => 'received', 'revision' => 1, 'created_by' => 'anika',
                'sla_due_at' => $now->copy()->addDays(5), 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('notifications')->insert([
            'notification_key' => (string) Str::ulid(), 'organization_id' => 'my-connect',
            'branch_id' => 'bengaluru', 'recipient_employee_id' => 'neha',
            'category' => 'message', 'title' => 'Neha alert', 'body' => 'Check callback',
            'status' => 'delivered', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('notifications')->insert([
            'notification_key' => (string) Str::ulid(), 'organization_id' => 'my-connect',
            'branch_id' => 'pune', 'recipient_employee_id' => 'sana',
            'category' => 'message', 'title' => 'Sana alert', 'body' => 'Other branch',
            'status' => 'delivered', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('privileged_audit')->insert([
            'entry_key' => (string) Str::ulid(), 'organization_id' => 'my-connect',
            'actor_employee_id' => 'anika', 'actor_role' => 'super_admin',
            'action' => 'governance.checked', 'reason' => 'Audit test',
            'occurred_at' => $now,
        ]);

        $this->signIn('neha');
        $neha = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.operations');
        $this->assertSame([], $neha['breakdowns']['branches']);
        $this->assertSame([], $neha['breakdowns']['teams']);
        $this->assertSame([], $neha['breakdowns']['members']);
        $this->assertSame(0, $neha['alerts']['open_privacy_requests']);
        $this->assertSame(0, $neha['alerts']['recent_audit_count']);
        $this->assertSame(1, $neha['alerts']['unread_notifications']);
        $this->getJson('/api/v1/telephony/availability')->assertOk()
            ->assertJsonPath('data.snapshot.branch_count', 1);

        $this->signIn('arjun');
        $arjun = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.operations');
        $this->assertSame([], $arjun['breakdowns']['branches']);
        $this->assertSame([], $arjun['breakdowns']['teams']);
        $memberIds = array_column($arjun['breakdowns']['members'], 'employee_id');
        $this->assertContains('neha', $memberIds);
        $this->assertNotContains('rohan', $memberIds);
        $this->assertNotContains('sana', $memberIds);
        $this->assertSame(0, $arjun['alerts']['open_privacy_requests']);
        $this->assertSame(0, $arjun['alerts']['recent_audit_count']);

        $this->signIn('mira');
        $mira = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.operations');
        $this->assertSame([], $mira['breakdowns']['branches']);
        $teamIds = array_column($mira['breakdowns']['teams'], 'id');
        $this->assertContains('blr-intake', $teamIds);
        $this->assertNotContains('pun-intake', $teamIds);
        $branchMemberIds = array_column($mira['breakdowns']['members'], 'employee_id');
        $this->assertContains('rohan', $branchMemberIds);
        $this->assertNotContains('sana', $branchMemberIds);
        $this->assertSame(1, $mira['alerts']['open_privacy_requests']);
        $this->assertSame(0, $mira['alerts']['recent_audit_count']);

        $this->signIn('anika');
        $anika = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.operations');
        $branchIds = array_column($anika['breakdowns']['branches'], 'id');
        $this->assertContains('bengaluru', $branchIds);
        $this->assertContains('pune', $branchIds);
        $this->assertSame(2, $anika['alerts']['open_privacy_requests']);
        $this->assertGreaterThanOrEqual(1, $anika['alerts']['recent_audit_count']);
    }
}
