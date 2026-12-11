<?php

namespace Tests\Feature;

use App\Models\User;
use App\Reporting\ReportExportWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

final class ReportExportSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now()]);
        Storage::fake('local');
        config(['filesystems.default' => 'local']);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version]);
    }

    public function test_csv_and_xlsx_neutralize_formula_injection_and_enforce_expiry_and_audit(): void
    {
        $writer = app(ReportExportWriter::class);

        $csv = $writer->toCsv(['Name', 'Note'], [
            ['=CMD|"/C calc"!A0', '+1+1'],
            ['-2+3', '@SUM(1+1)'],
            ["\t=1", " =HYPERLINK(\"http://evil\")"],
        ]);

        $this->assertStringContainsString("'=CMD", $csv);
        $this->assertStringContainsString("'+1+1", $csv);
        $this->assertStringContainsString("'-2+3", $csv);
        $this->assertStringContainsString("'@SUM", $csv);
        $this->assertStringContainsString("'\t=1", $csv);
        $this->assertStringContainsString("' =HYPERLINK", $csv);

        // XLSX must encode every cell as inlineStr text, never <f> formulas
        $xlsx = $writer->toXlsx(['Branch'], [['=1+1'], ['+cmd']]);
        $tmp = tempnam(sys_get_temp_dir(), 'test_xlsx_');
        file_put_contents($tmp, $xlsx);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        $this->assertIsString($sheet);
        $this->assertStringContainsString('t="inlineStr"', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet);

        // API export request -> private storage -> status hides storage_key -> download audited -> expired returns 410
        DB::table('branches')->where('id', 'bengaluru')->update(['name' => '=HYPERLINK("http://x")']);
        DB::table('call_sessions')->insert([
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
        ]);
        $this->signIn('mira');

        $export = $this->postJson('/api/v1/reports/exports', [
            'dashboard_type' => 'branch',
            'format' => 'csv',
        ])->assertStatus(202)->json('data');

        $this->assertArrayNotHasKey('storage_key', $export);
        $this->assertArrayNotHasKey('storage_disk', $export);

        $download = $this->get("/api/v1/reports/exports/{$export['id']}/download")->assertOk();
        $this->assertStringContainsString("'=HYPERLINK", $download->getContent());
        $this->assertSame(1, DB::table('report_export_audit_logs')->where('report_export_id', $export['id'])->where('action', 'downloaded')->count());

        // Expired export returns 410 Gone
        DB::table('report_exports')->where('id', $export['id'])->update([
            'expires_at' => now('UTC')->subMinute()->format('Y-m-d H:i:s.u'),
        ]);
        $this->get("/api/v1/reports/exports/{$export['id']}/download")->assertStatus(410);
    }
}
