<?php

namespace Tests\Feature;

use App\Crm\LeadImports;
use App\Jobs\PrepareCrmImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

final class CrmImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config(['crm.index_key' => base64_encode(random_bytes(32))]);
        Storage::fake();
    }

    public function test_queued_preview_is_branch_local_and_commit_replays_once(): void
    {
        $this->signIn('kabir');
        $remote = $this->postJson('/api/v1/crm/leads', [
            'title' => 'West contact', 'branch_id' => 'pune', 'request_id' => Str::uuid()->toString(),
            'name' => 'West only', 'phone' => '202 555 0123', 'country' => 'US',
        ])->assertCreated()->json('data.contact_id');
        $this->signIn('mira');
        Queue::fake();
        $file = "title,name,phone,country,reference\r\nFirst,Local customer,202 555 0123,US,A\r\nFirst,Local  customer,+1 202 555 0123,US,A\r\nSecond,Local customer,202 555 0123,US,B\r\nInvalid,Missing number,,US,C\r\n";
        $retry = Str::uuid()->toString();
        $id = $this->upload($file, requestId: $retry);
        $this->assertSame($id, $this->upload($file, requestId: $retry));
        Storage::assertExists('crm-imports/'.$id);
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('private', Storage::getVisibility('crm-imports/'.$id));
        }
        $url = '/api/v1/crm/imports/'.$id;
        $this->getJson($url)->assertJsonPath('data.status', 'queued');
        $this->assertDatabaseCount('crm_leads', 1);
        Queue::assertPushed(PrepareCrmImport::class, fn ($job) => $job->batch === $id && $job->revision === 1);
        app(LeadImports::class)->preview($id, 1);
        app(LeadImports::class)->preview($id, 1);
        $preview = $this->getJson($url)->assertOk()->assertJsonCount(4, 'data.rows')
            ->assertJsonPath('data.rows.0.status', 'ready')->assertJsonPath('data.rows.0.candidates', [])
            ->assertJsonPath('data.rows.1.status', 'duplicate')
            ->assertJsonPath('data.rows.2.status', 'review')->assertJsonPath('data.rows.2.earlier_rows', [2])
            ->assertJsonPath('data.rows.3.status', 'invalid');
        $preview->assertDontSee($remote)->assertDontSee('West only');
        $this->postJson($url.'/commit', ['revision' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('crm_leads', 1);
        $this->assertDatabaseCount('crm_contacts', 1);
        $request = ['revision' => 1, 'decisions' => [['row' => 4, 'action' => 'reuse_row', 'contact_row' => 2]]];
        $result = $this->postJson($url.'/commit', $request)->assertOk()->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.invalid', 1)->assertJsonPath('data.duplicates', 1)->json('data');
        $this->assertSame($result['leads'][0]['contact_id'], $result['leads'][1]['contact_id']);
        $this->postJson($url.'/commit', $request)->assertOk()->assertJsonPath('data', $result);
        $this->assertDatabaseCount('crm_leads', 3);
        $this->signIn('kabir');
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/commit', $request)->assertNotFound();

        $this->travel(25)->hours();
        app(LeadImports::class)->purge();
        Storage::assertMissing('crm-imports/'.$id);
        $this->assertDatabaseCount('crm_import_rows', 0);
        $this->signIn('mira');
        $this->postJson($url.'/commit', $request)->assertOk()->assertJsonPath('data', $result);
    }

    public function test_shared_phone_and_source_reference_conflicts_require_resolution_after_catalog_refresh(): void
    {
        $this->signIn('mira');
        $file = "title,name,phone,country,reference\nFirst,Person A,2025550123,US,A\n";
        $first = '/api/v1/crm/imports/'.$this->upload($file);
        $this->postJson($first.'/commit', ['revision' => 1])->assertOk()->assertJsonPath('data.created', 1);
        $file = "title,name,phone,country,reference\nFirst,Person A,2025550123,US,A\nChanged,Person A,2025550123,US,A\nSecond,Person B,2025550123,US,B\n";
        $second = '/api/v1/crm/imports/'.$this->upload($file);
        $this->getJson($second)->assertJsonPath('data.rows.0.status', 'duplicate')
            ->assertJsonPath('data.rows.1.status', 'conflict')->assertJsonPath('data.rows.2.status', 'review')
            ->assertJsonCount(1, 'data.rows.2.candidates');
        $this->postJson('/api/v1/crm/catalog-settings', ['kind' => 'source', 'label' => 'Inbound',
            'branch_id' => 'bengaluru', 'options' => []])->assertCreated();
        $this->postJson($second.'/commit', ['revision' => 1])->assertConflict();
        $this->postJson($second.'/preview', ['revision' => 1])->assertOk();
        $this->postJson($second.'/commit', ['revision' => 2, 'decisions' => [
            ['row' => 3, 'action' => 'skip'], ['row' => 4, 'action' => 'create'],
        ]])->assertOk()->assertJsonPath('data.created', 1);
        $third = '/api/v1/crm/imports/'.$this->upload("title,name,phone,country\nRepeat,Person A,2025550123,US\n");
        $preview = $this->getJson($third)->assertOk()->assertJsonCount(2, 'data.rows.0.candidates');
        $contact = collect($preview->json('data.rows.0.candidates'))->firstWhere('name', 'Person A')['id'];
        $this->postJson($third.'/commit', ['revision' => 1, 'decisions' => [
            ['row' => 2, 'action' => 'use_contact', 'contact_id' => $contact],
        ]])->assertOk()->assertJsonPath('data.leads.0.contact_id', $contact);
        $this->assertDatabaseCount('crm_contacts', 2);
    }

    public function test_xlsx_preview_rejects_formulas_and_resolves_mapped_typed_columns(): void
    {
        $this->signIn('mira');
        $field = $this->postJson('/api/v1/crm/catalog-settings', ['kind' => 'field', 'label' => 'Units',
            'branch_id' => 'bengaluru', 'options' => ['required' => true, 'type' => 'integer']])->assertCreated()->json('data.id');
        $path = tempnam(sys_get_temp_dir(), 'crm-xlsx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns:r="urn:relationships"><sheets><sheet r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="rId1" Type="urn:test/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $xml = '<worksheet><sheetData><row r="1">';
        foreach (['Subject', 'Person', 'Telephone', 'Region', 'Quantity'] as $header) {
            $xml .= '<c t="inlineStr"><is><t>'.$header.'</t></is></c>';
        }
        $xml .= '</row>';
        foreach ([2 => '<v>3</v>', 3 => '<f>1+2</f><v>3</v>', 4 => '<v>3.5</v>'] as $row => $quantity) {
            $xml .= '<row r="'.$row.'"><c t="inlineStr"><is><t>Request '.$row.'</t></is></c><c t="inlineStr"><is><t>Customer</t></is></c>'
                .'<c t="inlineStr"><is><t>2025550123</t></is></c><c t="inlineStr"><is><t>US</t></is></c><c>'.$quantity.'</c></row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml.'</sheetData></worksheet>');
        $zip->close();
        $contents = file_get_contents($path);
        unlink($path);
        $url = '/api/v1/crm/imports/'.$this->upload($contents, 'xlsx', mapping: [
            'title' => 'Subject', 'name' => 'Person', 'phone' => 'Telephone', 'country' => 'Region', 'field:'.$field => 'Quantity',
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.rows.0.status', 'ready')
            ->assertJsonPath('data.rows.1.errors.row.0', 'Formula cells are not allowed.')
            ->assertJsonPath('data.rows.2.status', 'invalid');
        $lead = $this->postJson($url.'/commit', ['revision' => 1])->assertOk()
            ->assertJsonPath('data.invalid', 2)->json('data.leads.0.id');
        $this->getJson('/api/v1/crm/leads/'.$lead)->assertOk()->assertJsonPath('data.attribution.custom_fields.0.value', 3);
        $bad = '/api/v1/crm/imports/'.$this->upload("title,name,phone,country\n\"Unclosed,Contact,2025550123,US");
        $this->getJson($bad)->assertOk()->assertJsonPath('data.status', 'failed');
    }

    private function upload(string $contents, string $format = 'csv', ?string $requestId = null, array $mapping = []): string
    {
        return $this->post('/api/v1/crm/imports', [
            'file' => UploadedFile::fake()->createWithContent('source.'.$format, $contents),
            'branch_id' => 'bengaluru', 'request_id' => $requestId ?? Str::uuid()->toString(), 'columns' => json_encode($mapping),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    private function signIn(string $id): void
    {
        $user = User::where('email', $id.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }
}
