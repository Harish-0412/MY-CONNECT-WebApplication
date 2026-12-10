<?php

namespace Tests\Feature;

use App\Identity\WorkforceAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrganizationBulkSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    public function test_super_admin_can_download_xlsx_and_csv_templates(): void
    {
        $this->signIn('anika');

        $csv = $this->get('/api/v1/organization/bulk-setup/template?format=csv')->assertOk();
        $this->assertStringContainsString('branch,branch_location', $csv->streamedContent());
        $this->assertStringContainsString('restrictions,access_points', $csv->streamedContent());

        $xlsx = $this->get('/api/v1/organization/bulk-setup/template?format=xlsx')->assertOk();
        $binary = $xlsx->streamedContent();
        $this->assertStringStartsWith('PK', $binary);

        $this->signIn('mira');
        $this->get('/api/v1/organization/bulk-setup/template?format=csv')->assertForbidden();
    }

    public function test_super_admin_can_upload_preview_and_commit_organization_spreadsheet_to_database(): void
    {
        $this->signIn('anika');
        config(['identity.expose_invitation_links' => true]);

        $csv = implode("\n", [
            'branch,branch_location,branch_description,branch_capacity,branch_admin_email,department,department_description,department_leader_email,team,team_description,team_capacity,team_leader_email,worker_name,worker_email,role,call_endpoint,extension,restrictions,access_points,notes',
            'Chennai Hub,"Chennai, India",Tamil Nadu operations,50,divya@acme.test,,,,,,,,Divya Rao,divya@acme.test,branch_admin,+914440001001,,"branch_only; mfa_required; no_crm_import","workspace.read; directory.read; structure.read; teams.manage; workforce.manage; crm.read",Chennai Branch Admin',
            'Chennai Hub,"Chennai, India",Tamil Nadu operations,50,divya@acme.test,Sales Ops,Inbound sales ops,karthik@acme.test,Enterprise Desk,Enterprise leads,20,karthik@acme.test,Karthik Subramanian,karthik@acme.test,team_leader,+914440001002,2001,"team_only; no_org_manage","workspace.read; directory.read; structure.read; crm.read; crm.assign; schedule.manage; telephony.read; telephony.call",Enterprise Lead',
            'Chennai Hub,"Chennai, India",Tamil Nadu operations,50,divya@acme.test,Sales Ops,Inbound sales ops,karthik@acme.test,Enterprise Desk,Enterprise leads,20,karthik@acme.test,Priya Nair,priya@acme.test,employee,+914440001003,2002,"own_work_only; deny:telephony.manual_dial","workspace.read; directory.read; crm.read; telephony.read; telephony.call; telephony.manual_dial",Restricted manual dial',
            'Chennai Hub,"Chennai, India",Tamil Nadu operations,50,divya@acme.test,Support Ops,Customer support,,Tier 2 Queue,Escalations,10,,,,,,,"",,,"Empty queue"',
            'Bad Hub,,,,,,,,,Bad Team,,,Invalid Escalation,bad@acme.test,employee,+914440001004,,"own_work_only","branches.manage",Privilege escalation attempt',
        ]);

        $preview = $this->post('/api/v1/organization/bulk-setup', [
            'request_id' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('org-setup.csv', $csv),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        $this->assertSame(5, $preview['totals']['total']);
        $this->assertSame(3, $preview['totals']['accepted']);
        $this->assertSame(1, $preview['totals']['structure_only']);
        $this->assertSame(1, $preview['totals']['rejected']);

        $committed = $this->postJson('/api/v1/organization/bulk-setup/'.$preview['id'].'/commit')
            ->assertOk()
            ->json('data');

        $this->assertFalse($committed['replayed']);
        $this->assertSame(1, $committed['result']['branches_created']);
        $this->assertSame(2, $committed['result']['departments_created']);
        $this->assertSame(2, $committed['result']['teams_created']);
        $this->assertSame(3, $committed['result']['workers_invited']);
        $this->assertSame(1, $committed['result']['skipped']);
        $this->assertCount(3, $committed['invitations']);

        $branch = DB::table('branches')->where('name', 'Chennai Hub')->first();
        $this->assertNotNull($branch);
        $this->assertSame('Chennai, India', $branch->location);
        $this->assertSame(50, (int) $branch->member_capacity);
        $this->assertSame('divya@acme.test', $branch->leader_email);

        $salesDept = DB::table('departments')->where('branch_id', $branch->id)->where('name', 'Sales Ops')->first();
        $this->assertNotNull($salesDept);

        $deskTeam = DB::table('teams')->where('branch_id', $branch->id)->where('name', 'Enterprise Desk')->first();
        $this->assertNotNull($deskTeam);
        $this->assertSame($salesDept->id, $deskTeam->department_id);

        $priyaUser = User::where('email', 'priya@acme.test')->firstOrFail();
        $priyaEmployee = DB::table('employees')->where('user_id', $priyaUser->id)->first();
        $this->assertNotNull($priyaEmployee);
        $this->assertSame('2002', $priyaEmployee->extension);

        $access = app(WorkforceAccess::class);
        $priyaPermissions = $access->permissions($priyaEmployee);
        $this->assertContains('telephony.call', $priyaPermissions);
        $this->assertNotContains('telephony.manual_dial', $priyaPermissions);

        $divyaUser = User::where('email', 'divya@acme.test')->firstOrFail();
        $divyaEmployee = DB::table('employees')->where('user_id', $divyaUser->id)->first();
        $this->assertNotContains('crm.import', $access->permissions($divyaEmployee));

        $replay = $this->postJson('/api/v1/organization/bulk-setup/'.$preview['id'].'/commit')
            ->assertOk()
            ->json('data');
        $this->assertTrue($replay['replayed']);
    }

    public function test_uploaded_xlsx_template_can_be_re_uploaded_and_loaded(): void
    {
        $this->signIn('anika');
        $xlsx = $this->get('/api/v1/organization/bulk-setup/template?format=xlsx')->assertOk()->streamedContent();

        $preview = $this->post('/api/v1/organization/bulk-setup', [
            'request_id' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('template.xlsx', $xlsx),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        $this->assertSame(6, $preview['totals']['total']);
        $this->assertSame(6, $preview['totals']['accepted']);
        $this->assertSame(0, $preview['totals']['rejected']);

        $committed = $this->postJson('/api/v1/organization/bulk-setup/'.$preview['id'].'/commit')
            ->assertOk()
            ->json('data');
        $this->assertSame(2, $committed['result']['branches_created']);
        $this->assertSame(2, $committed['result']['departments_created']);
        $this->assertSame(2, $committed['result']['teams_created']);
        $this->assertSame(6, $committed['result']['workers_invited']);
    }
}
