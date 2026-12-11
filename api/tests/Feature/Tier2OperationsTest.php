<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

final class Tier2OperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config(['crm.index_key' => base64_encode(random_bytes(32)), 'crm.import_max_rows' => 50]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function enquiry(array $values = []): array
    {
        return $values + ['name' => 'Casey', 'phone' => '(202) 555-0123', 'country' => 'US',
            'title' => 'First enquiry', 'branch_id' => 'bengaluru', 'request_id' => (string) Str::uuid()];
    }

    private function upload(string $content, string $branch = 'bengaluru', string $name = 'leads.csv'): array
    {
        return $this->post('/api/v1/crm/imports', [
            'branch_id' => $branch, 'request_id' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent($name, $content),
        ], ['Accept' => 'application/json'])->json('data');
    }

    public function test_spreadsheet_preview_commit_and_replay_are_branch_local(): void
    {
        $this->signIn('mira');
        $csv = "title,name,phone,country\nFirst call,Casey Jones,+1 202 555 0123,US\n"
            ."Second call,Alex Kim,+1 202 555 0144,US\nSecond call,Alex Kim,+1 202 555 0144,US\n"
            ."Follow up,Alex Kim,+1 202 555 0144,US\nBad number,Pat Doe,0,US\nFormula,Sam Lee,=1+1,US\n";
        $preview = $this->upload($csv);
        $this->assertSame(6, $preview['totals']['total']);
        $this->assertSame(3, $preview['totals']['accepted']);
        $this->assertSame(1, $preview['totals']['duplicate']);
        $this->assertSame(2, $preview['totals']['rejected']);
        $batch = $preview['id'];

        $replay = $this->upload($csv);
        $this->assertNotSame($batch, $replay['id']);

        $committed = $this->postJson('/api/v1/crm/imports/'.$batch.'/commit')->assertOk()->json('data');
        $this->assertSame(2, $committed['contacts']);
        $this->assertSame(3, $committed['leads']);
        $contacts = DB::table('crm_contacts')->where('branch_id', 'bengaluru')->where('name', 'Alex Kim')->get(['id']);
        $this->assertSame(1, $contacts->count(), 'Alex Kim contacts: '.json_encode($contacts));
        $this->assertSame(2, DB::table('crm_leads')->where('contact_id', $contacts->first()->id)->count());
        $this->assertSame('Bengaluru', $preview['branch']);
        $this->assertSame(3, DB::table('crm_leads')->count());
        $again = $this->postJson('/api/v1/crm/imports/'.$batch.'/commit')->assertOk()->json('data');
        $this->assertTrue($again['replayed']);
        $this->assertSame(3, DB::table('crm_leads')->count());
        $this->assertSame(2, DB::table('crm_contacts')->count());

        $rows = $this->getJson('/api/v1/crm/imports/'.$batch.'/rows')->assertOk()->json('data');
        $this->assertCount(6, $rows);
        $this->assertSame('duplicate', $rows[2]['status']);
        $this->assertStringContainsString('repeats row 3', $rows[2]['errors'][0]);
        $this->assertSame('accepted', $rows[3]['status']);
        $this->assertSame('rejected', $rows[4]['status']);
        $this->assertStringContainsString('valid phone', $rows[4]['errors'][0]);
        $this->assertSame('rejected', $rows[5]['status']);
        $this->assertStringContainsString('formula', $rows[5]['errors'][0]);

        $this->signIn('kabir');
        $other = $this->upload("title,name,phone,country\nPune call,Casey Jones,+1 202 555 0123,US\n", 'pune');
        $this->assertSame(1, $other['totals']['accepted']);
        $this->postJson('/api/v1/crm/imports/'.$other['id'].'/commit')->assertOk();
        $this->assertSame(1, DB::table('crm_contacts')->where('branch_id', 'pune')->count());
        $this->getJson('/api/v1/crm/imports/'.$batch)->assertNotFound();
        $this->postJson('/api/v1/crm/imports/'.$batch.'/commit')->assertNotFound();
    }

    public function test_xlsx_formula_cells_and_duplicate_file_headers_are_rejected(): void
    {
        $this->signIn('mira');
        $valid = $this->xlsx([['title', 'name', 'phone', 'country'], ['XLSX enquiry', 'Riley Park', '+12025550199', 'US']]);
        $preview = $this->upload($valid, 'bengaluru', 'leads.xlsx');
        $this->assertSame(1, $preview['totals']['accepted']);
        $this->postJson('/api/v1/crm/imports/'.$preview['id'].'/commit')->assertOk();
        $this->assertSame(1, DB::table('crm_leads')->where('title', 'XLSX enquiry')->count());

        $formula = $this->xlsx([['title', 'name', 'phone', 'country'], ['Formula', 'Riley Park', '=SUM(1,2)', 'US']], formula: true);
        $this->post('/api/v1/crm/imports', ['branch_id' => 'bengaluru', 'request_id' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('bad.xlsx', $formula)],
            ['Accept' => 'application/json'])->assertUnprocessable();

        $this->post('/api/v1/crm/imports', ['branch_id' => 'bengaluru', 'request_id' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('bad.csv', "name,name\nA,B\n")],
            ['Accept' => 'application/json'])->assertUnprocessable();
        $this->signIn('neha');
        $this->post('/api/v1/crm/imports', ['branch_id' => 'bengaluru', 'request_id' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('ok.csv', "title,name,phone,country\nA,B,+12025550198,US\n")],
            ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_manual_and_round_robin_assignment_keep_versions_and_history(): void
    {
        $this->signIn('mira');
        $unassigned = $this->postJson('/api/v1/crm/leads', $this->enquiry())->assertCreated()->json('data');
        $second = $this->postJson('/api/v1/crm/leads', $this->enquiry(['name' => 'Dana', 'phone' => '+12025550177', 'title' => 'Second']))
            ->assertCreated()->json('data');
        $queue = $this->getJson('/api/v1/crm/queues')->assertOk()->json('data');
        $this->assertCount(2, $queue);

        $this->postJson('/api/v1/crm/assignments', ['request_id' => (string) Str::uuid(),
            'lead_ids' => [$unassigned['id']], 'employee_id' => 'sana'])->assertUnprocessable();
        $applied = $this->postJson('/api/v1/crm/assignments', ['request_id' => (string) Str::uuid(),
            'lead_ids' => [$unassigned['id']], 'lead_versions' => [$unassigned['id'] => 1],
            'employee_id' => 'neha'])->assertOk()->json('data');
        $this->assertSame(1, $applied['assigned']);
        $this->getJson('/api/v1/crm/leads/'.$unassigned['id'].'/assignments')->assertOk()->assertJsonPath('data.0.employee_id', 'neha');
        $this->postJson('/api/v1/crm/assignments', ['request_id' => (string) Str::uuid(),
            'lead_ids' => [$unassigned['id']], 'lead_versions' => [$unassigned['id'] => 1],
            'employee_id' => 'rohan'])->assertUnprocessable();

        $distribution = $this->postJson('/api/v1/crm/assignments/round-robin', ['request_id' => (string) Str::uuid(),
            'branch_id' => 'bengaluru', 'lead_ids' => [$second['id']]])->assertOk()->json('data');
        $this->assertSame(1, $distribution['assigned']);
        $this->assertContains(DB::table('crm_leads')->where('id', $second['id'])->value('owner_id'), ['neha', 'rohan', 'arjun']);

        $this->postJson('/api/v1/workforce/employees/neha/deactivate', ['revision' => 1, 'reason' => 'Left the organization'])->assertNoContent();
        $this->assertNull(DB::table('crm_leads')->where('id', $unassigned['id'])->value('owner_id'));
        $this->assertSame(1, DB::table('crm_assignments')->where('lead_id', $unassigned['id'])->where('rule', 'offboarding')->count());
        $this->getJson('/api/v1/crm/queues')->assertOk()
            ->assertJsonPath('meta.total', DB::table('crm_leads')->whereNull('owner_id')->count());
        $this->signIn('neha');
        $this->getJson('/api/v1/crm/queues')->assertForbidden();
    }

    public function test_team_leader_cannot_assign_across_teams_or_request_another_team_pool(): void
    {
        $this->signIn('mira');
        $lead = $this->postJson('/api/v1/crm/leads', $this->enquiry())->assertCreated()->json('data');
        DB::table('crm_leads')->where('id', $lead['id'])->update(['team_id' => 'blr-intake']);
        $payload = ['request_id' => (string) Str::uuid(), 'lead_ids' => [$lead['id']], 'employee_id' => 'rohan'];

        $this->signIn('arjun');
        $this->getJson('/api/v1/crm/assignment-owners?branch_id=bengaluru')->assertOk()
            ->assertJsonMissing(['id' => 'rohan']);
        $this->getJson('/api/v1/crm/assignment-owners?branch_id=bengaluru&team_id=blr-follow-up')->assertUnprocessable();
        $this->postJson('/api/v1/crm/assignments', $payload)->assertUnprocessable();
        $this->postJson('/api/v1/crm/assignments', array_replace($payload, ['employee_id' => null]))->assertUnprocessable();
        $this->postJson('/api/v1/crm/assignments/round-robin', [
            'request_id' => (string) Str::uuid(), 'branch_id' => 'bengaluru', 'team_id' => 'blr-follow-up',
            'lead_ids' => [$lead['id']],
        ])->assertUnprocessable();
        $this->postJson('/api/v1/crm/assignments/round-robin', [
            'request_id' => (string) Str::uuid(), 'branch_id' => 'bengaluru', 'lead_ids' => [$lead['id']],
        ])->assertOk();
        $this->assertContains(DB::table('crm_leads')->where('id', $lead['id'])->value('owner_id'), ['arjun', 'neha']);

        $this->signIn('mira');
        $this->getJson('/api/v1/crm/assignment-owners?branch_id=bengaluru&team_id=pun-intake')->assertUnprocessable();
        $this->getJson('/api/v1/crm/assignment-owners?branch_id=pune')->assertNotFound();
        $this->signIn('anika');
        $this->getJson('/api/v1/crm/assignment-owners?branch_id=pune&team_id=pun-intake')->assertOk();
    }

    public function test_privacy_request_lifecycle_suppresses_and_erases_contact(): void
    {
        $this->signIn('mira');
        $lead = $this->postJson('/api/v1/crm/leads', $this->enquiry())->assertCreated()->json('data');
        $this->putJson('/api/v1/privacy/contacts/'.$lead['contact_id'].'/preferences', ['channel' => 'call',
            'purpose' => 'marketing', 'state' => 'granted', 'source' => 'web_form'])->assertOk();
        $request = $this->postJson('/api/v1/privacy/requests', ['branch_id' => 'bengaluru', 'kind' => 'opt_out',
            'channel' => 'call', 'contact_id' => $lead['contact_id'], 'details' => 'Asked not to be called.'])
            ->assertCreated()->json('data');
        $this->assertSame('received', $request['status']);
        $this->assertStringStartsWith('PR-', $request['reference']);

        $this->patchJson('/api/v1/privacy/requests/'.$request['id'], ['revision' => 1, 'status' => 'fulfilled'])->assertUnprocessable();
        $verifying = $this->patchJson('/api/v1/privacy/requests/'.$request['id'], ['revision' => 1, 'status' => 'verifying'])
            ->assertOk()->json('data');
        $this->assertSame(2, $verifying['revision']);
        $approved = $this->patchJson('/api/v1/privacy/requests/'.$request['id'], ['revision' => 2, 'status' => 'approved',
            'reason' => 'Identity confirmed by call-back.'])->assertOk()->json('data');
        $fulfilled = $this->postJson('/api/v1/privacy/requests/'.$request['id'].'/fulfil', ['revision' => $approved['revision']])
            ->assertOk()->json('data');
        $this->assertSame('fulfilled', $fulfilled['status']);
        $this->assertTrue($fulfilled['suppressed']);
        $this->assertSame('opt_out', DB::table('crm_suppressions')->value('reason'));
        $preferences = $this->getJson('/api/v1/privacy/contacts/'.$lead['contact_id'].'/preferences')->assertOk()->json('data');
        $this->assertTrue($preferences['suppressed']);
        $this->assertSame('opted_out', $preferences['items'][0]['state']);

        $this->postJson('/api/v1/crm/imports', ['branch_id' => 'bengaluru', 'request_id' => (string) Str::uuid(),
            'file' => UploadedFile::fake()->createWithContent('again.csv', "title,name,phone,country\nAgain,Casey,+12025550123,US\n")])
            ->assertCreated()->assertJsonPath('data.totals.rejected', 1);

        $erasure = $this->postJson('/api/v1/privacy/requests', ['branch_id' => 'bengaluru', 'kind' => 'erasure',
            'channel' => 'email', 'contact_id' => $lead['contact_id']])->assertCreated()->json('data');
        $this->patchJson('/api/v1/privacy/requests/'.$erasure['id'], ['revision' => 1, 'status' => 'verifying'])->assertOk();
        $approved = $this->patchJson('/api/v1/privacy/requests/'.$erasure['id'], ['revision' => 2, 'status' => 'approved'])->assertOk()->json('data');
        $this->postJson('/api/v1/privacy/requests/'.$erasure['id'].'/fulfil', ['revision' => $approved['revision']])->assertOk();
        $this->assertNotNull(DB::table('crm_contacts')->where('id', $lead['contact_id'])->value('erased_at'));
        $this->assertSame('Erased contact', DB::table('crm_contacts')->where('id', $lead['contact_id'])->value('name'));

        $this->signIn('neha');
        $this->getJson('/api/v1/privacy/requests')->assertForbidden();
        $this->getJson('/api/v1/crm/imports')->assertForbidden();
    }

    private function xlsx(array $rows, bool $formula = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $strings = [];
        $sheet = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach ($rows as $rowIndex => $row) {
            $sheet .= '<row r="'.($rowIndex + 1).'">';
            foreach ($row as $column => $value) {
                $reference = chr(65 + $column).($rowIndex + 1);
                if ($formula && $rowIndex === 1 && $column === 2) {
                    $sheet .= '<c r="'.$reference.'"><f>SUM(1,2)</f><v>3</v></c>';

                    continue;
                }
                $strings[] = htmlspecialchars((string) $value, ENT_XML1);
                $sheet .= '<c r="'.$reference.'" t="s"><v>'.(count($strings) - 1).'</v></c>';
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Leads" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .implode('', array_map(fn ($value) => '<si><t>'.$value.'</t></si>', $strings)).'</sst>');
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }
}
