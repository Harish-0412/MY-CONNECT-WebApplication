<?php

namespace App\Reporting;

use App\Jobs\ProcessReportExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

final class ReportExportService
{
    public const MAX_EXPORT_ROWS = 5000;

    public const EXPIRY_HOURS = 24;

    public function __construct(
        private ReportingService $reporting,
        private ReportExportWriter $writer,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function requestExport(stdClass $actor, string $dashboardType, string $format, array $input, ?string $ip = null): array
    {
        $this->reporting->authorizeDashboard($actor, $dashboardType);
        $filter = ReportFilter::fromInput($actor, $input);

        $id = (string) Str::ulid();
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');

        DB::transaction(function () use ($id, $actor, $dashboardType, $format, $filter, $now, $ip): void {
            DB::table('report_exports')->insert([
                'id' => $id,
                'organization_id' => $actor->organization_id,
                'requested_by_employee_id' => $actor->id,
                'actor_role' => $actor->role,
                'actor_branch_id' => $actor->branch_id,
                'actor_team_id' => $actor->team_id,
                'dashboard_type' => $dashboardType,
                'format' => $format,
                'filters' => json_encode($filter->toArray(), JSON_THROW_ON_ERROR),
                'status' => 'queued',
                'max_rows' => self::MAX_EXPORT_ROWS,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('report_export_audit_logs')->insert([
                'id' => (string) Str::ulid(),
                'report_export_id' => $id,
                'organization_id' => $actor->organization_id,
                'actor_employee_id' => $actor->id,
                'actor_role' => $actor->role,
                'action' => 'requested',
                'ip_address' => $ip,
                'created_at' => $now,
            ]);
        }, 3);

        ProcessReportExport::dispatch($id)->afterCommit();

        return $this->status($actor, $id);
    }

    public function processExport(string $exportId): void
    {
        $export = DB::transaction(function () use ($exportId): ?stdClass {
            $row = DB::table('report_exports')->where('id', $exportId)->lockForUpdate()->first();
            if (! $row || ! in_array($row->status, ['queued', 'failed'], true)) {
                return null;
            }
            DB::table('report_exports')->where('id', $exportId)->update([
                'status' => 'processing',
                'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            return $row;
        }, 3);

        if (! $export) {
            return;
        }

        try {
            $requester = DB::table('employees')->where('id', $export->requested_by_employee_id)->first();
            if (! $requester || ! $requester->active) {
                throw new \RuntimeException('Requesting employee is no longer active.');
            }

            $filters = json_decode($export->filters, true, flags: JSON_THROW_ON_ERROR);
            $filter = ReportFilter::fromInput($requester, $filters);
            $rows = $this->reporting->exportRows($requester, $export->dashboard_type, $filter);
            $limited = array_slice($rows, 0, (int) $export->max_rows);

            $headers = [
                'Dimension ID', 'Dimension', 'Calls', 'Answered', 'Answer Rate (%)',
                'Missed', 'Missed Rate (%)', 'Avg Talk (s)', 'Leads Created',
                'Lead Conversions', 'Conversion Rate (%)', 'Tasks Total', 'Tasks Completed',
                'Follow-up Completion (%)', 'Dispositions Total', 'Dispositions Completed',
                'Disposition Completion (%)', 'First Response (s)', 'Productivity Actions',
            ];

            $matrix = array_map(fn (array $r): array => [
                $r['dimension_id'],
                $r['dimension_label'],
                $r['call_count'],
                $r['answered_calls'],
                $r['answer_rate'],
                $r['missed_calls'],
                $r['missed_call_rate'],
                $r['average_talk_time_seconds'],
                $r['leads_created'],
                $r['lead_conversions'],
                $r['conversion_rate'],
                $r['tasks_total'],
                $r['tasks_completed'],
                $r['follow_up_completion_rate'],
                $r['dispositions_total'],
                $r['dispositions_completed'],
                $r['disposition_completion_rate'],
                $r['first_response_time_seconds'],
                $r['productivity_actions'],
            ], $limited);

            $bytes = $export->format === 'xlsx'
                ? $this->writer->toXlsx($headers, $matrix)
                : $this->writer->toCsv($headers, $matrix);

            $diskName = (string) config('filesystems.default', 'local');
            $storageKey = 'report-exports/'.$export->organization_id.'/'.$export->id.'.'.$export->format;
            $stored = Storage::disk($diskName)->put($storageKey, $bytes, ['visibility' => 'private']);
            if (! $stored) {
                throw new \RuntimeException('Could not write export object to private storage.');
            }

            $now = CarbonImmutable::now('UTC');
            DB::table('report_exports')->where('id', $export->id)->update([
                'status' => 'completed',
                'row_count' => count($limited),
                'size_bytes' => strlen($bytes),
                'storage_disk' => $diskName,
                'storage_key' => $storageKey,
                'checksum_sha256' => hash('sha256', $bytes),
                'expires_at' => $now->addHours(self::EXPIRY_HOURS)->format('Y-m-d H:i:s.u'),
                'completed_at' => $now->format('Y-m-d H:i:s.u'),
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
        } catch (Throwable $exception) {
            DB::table('report_exports')->where('id', $export->id)->update([
                'status' => 'failed',
                'error_message' => Str::limit($exception->getMessage(), 450, ''),
                'updated_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(stdClass $actor): array
    {
        return DB::table('report_exports')
            ->where('organization_id', $actor->organization_id)
            ->when($actor->role !== 'super_admin', fn ($q) => $q->where('requested_by_employee_id', $actor->id))
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map($this->present(...))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function status(stdClass $actor, string $id): array
    {
        $row = DB::table('report_exports')
            ->where('organization_id', $actor->organization_id)
            ->where('id', $id)
            ->first();
        if (! $row) {
            abort(404, 'Export request not found.');
        }

        $this->assertAuthorizedForExport($actor, $row, null, false);

        return $this->present($row);
    }

    /**
     * @return array{filename: string, mime: string, content: string}
     */
    public function download(stdClass $actor, string $id, ?string $ip = null): array
    {
        $row = DB::table('report_exports')
            ->where('organization_id', $actor->organization_id)
            ->where('id', $id)
            ->first();
        if (! $row) {
            abort(404, 'Export request not found.');
        }

        $this->assertAuthorizedForExport($actor, $row, $ip, true);

        if ($row->status !== 'completed' || ! $row->storage_key) {
            abort(409, 'Export is not ready for download.');
        }

        if ($row->expires_at && CarbonImmutable::parse($row->expires_at, 'UTC')->lte(CarbonImmutable::now('UTC'))) {
            DB::table('report_exports')->where('id', $row->id)->update(['status' => 'expired']);
            abort(410, 'This export link has expired.');
        }

        $disk = Storage::disk((string) ($row->storage_disk ?: config('filesystems.default', 'local')));
        if (! $disk->exists($row->storage_key)) {
            abort(404, 'Export file is unavailable.');
        }

        $content = $disk->get($row->storage_key);

        DB::table('report_export_audit_logs')->insert([
            'id' => (string) Str::ulid(),
            'report_export_id' => $row->id,
            'organization_id' => $actor->organization_id,
            'actor_employee_id' => $actor->id,
            'actor_role' => $actor->role,
            'action' => 'downloaded',
            'ip_address' => $ip,
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        return [
            'filename' => "my-connect-{$row->dashboard_type}-report-{$row->id}.{$row->format}",
            'mime' => $row->format === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'text/csv; charset=UTF-8',
            'content' => (string) $content,
        ];
    }

    private function assertAuthorizedForExport(stdClass $actor, stdClass $row, ?string $ip, bool $auditDeny): void
    {
        $permitted = $row->requested_by_employee_id === $actor->id
            && $row->actor_role === $actor->role
            && $row->actor_branch_id === $actor->branch_id
            && $row->actor_team_id === $actor->team_id;

        if (! $permitted && $actor->role === 'super_admin') {
            $permitted = true;
        }

        if (! $permitted) {
            if ($auditDeny) {
                DB::table('report_export_audit_logs')->insert([
                    'id' => (string) Str::ulid(),
                    'report_export_id' => $row->id,
                    'organization_id' => $actor->organization_id,
                    'actor_employee_id' => $actor->id,
                    'actor_role' => $actor->role,
                    'action' => 'denied',
                    'ip_address' => $ip,
                    'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
            }
            abort(403, 'You are not authorized to access this export.');
        }
    }

    /**
     * Never exposes private storage_key or storage_disk paths.
     *
     * @return array<string, mixed>
     */
    private function present(stdClass $row): array
    {
        return [
            'id' => $row->id,
            'dashboard_type' => $row->dashboard_type,
            'format' => $row->format,
            'status' => $row->status,
            'row_count' => (int) $row->row_count,
            'max_rows' => (int) $row->max_rows,
            'size_bytes' => $row->size_bytes !== null ? (int) $row->size_bytes : null,
            'error_message' => $row->error_message,
            'expires_at' => $row->expires_at ? CarbonImmutable::parse($row->expires_at, 'UTC')->toIso8601String() : null,
            'completed_at' => $row->completed_at ? CarbonImmutable::parse($row->completed_at, 'UTC')->toIso8601String() : null,
            'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601String(),
        ];
    }
}
