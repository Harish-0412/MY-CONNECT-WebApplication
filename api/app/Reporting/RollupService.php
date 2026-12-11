<?php

namespace App\Reporting;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

final class RollupService
{
    public function __construct(private ReportingService $reporting) {}

    /**
     * Idempotently rebuild daily and hourly rollups for an organization date range.
     *
     * @return array<string, mixed>
     */
    public function rebuild(
        string $organizationId,
        string $fromDate,
        string $toDate,
        string $granularity = 'both',
        ?string $triggeredBy = null,
        ?string $reason = null,
    ): array {
        $org = DB::table('organizations')->where('id', $organizationId)->first();
        if (! $org) {
            abort(404, 'Organization not found.');
        }

        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        $timezone = $org->timezone ?: 'UTC';
        $startedAt = CarbonImmutable::now('UTC');
        $runId = (string) Str::ulid();

        DB::table('report_rollup_runs')->insert([
            'id' => $runId,
            'organization_id' => $organizationId,
            'granularity' => $granularity,
            'bucket_from' => $fromDate,
            'bucket_to' => $toDate,
            'status' => 'running',
            'triggered_by' => $triggeredBy,
            'reason' => $reason,
            'rows_written' => 0,
            'started_at' => $startedAt->format('Y-m-d H:i:s.u'),
        ]);

        try {
            $rowsWritten = DB::transaction(function () use ($organizationId, $timezone, $fromDate, $toDate, $granularity): int {
                DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->first();

                $filter = new ReportFilter(
                    organizationId: $organizationId,
                    timezone: $timezone,
                    fromDate: $fromDate,
                    toDate: $toDate,
                    startUtc: CarbonImmutable::parse($fromDate, $timezone)->startOfDay()->utc(),
                    endUtc: CarbonImmutable::parse($toDate, $timezone)->addDay()->startOfDay()->utc(),
                    granularity: 'hourly',
                    branchId: null,
                    departmentId: null,
                    teamId: null,
                    employeeId: null,
                    campaignId: null,
                    sourceId: null,
                    direction: null,
                    callStatus: null,
                    stageId: null,
                    dispositionId: null,
                    sortBy: 'call_count',
                    sortDir: 'desc',
                    page: 1,
                    perPage: 100,
                );

                $dataset = $this->reporting->collectFilteredDataset($filter);
                $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
                $written = 0;

                if (in_array($granularity, ['daily', 'both'], true)) {
                    DB::table('report_rollup_daily')
                        ->where('organization_id', $organizationId)
                        ->where('local_date', '>=', $fromDate)
                        ->where('local_date', '<=', $toDate)
                        ->delete();

                    $dailyRows = $this->aggregateBuckets($dataset, $filter, false, $now);
                    foreach (array_chunk($dailyRows, 200) as $chunk) {
                        DB::table('report_rollup_daily')->insert($chunk);
                        $written += count($chunk);
                    }
                }

                if (in_array($granularity, ['hourly', 'both'], true)) {
                    DB::table('report_rollup_hourly')
                        ->where('organization_id', $organizationId)
                        ->where('local_date', '>=', $fromDate)
                        ->where('local_date', '<=', $toDate)
                        ->delete();

                    $hourlyRows = $this->aggregateBuckets($dataset, $filter, true, $now);
                    foreach (array_chunk($hourlyRows, 200) as $chunk) {
                        DB::table('report_rollup_hourly')->insert($chunk);
                        $written += count($chunk);
                    }
                }

                return $written;
            }, 3);

            $finishedAt = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('report_rollup_runs')->where('id', $runId)->update([
                'status' => 'completed',
                'rows_written' => $rowsWritten,
                'finished_at' => $finishedAt,
            ]);

            return [
                'run_id' => $runId,
                'status' => 'completed',
                'rows_written' => $rowsWritten,
                'from' => $fromDate,
                'to' => $toDate,
                'granularity' => $granularity,
            ];
        } catch (Throwable $exception) {
            DB::table('report_rollup_runs')->where('id', $runId)->update([
                'status' => 'failed',
                'error_message' => Str::limit($exception->getMessage(), 450, ''),
                'finished_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            throw $exception;
        }
    }

    /**
     * Create an immutable point-in-time reporting snapshot for an organization period.
     *
     * @return array<string, mixed>
     */
    public function createSnapshot(
        stdClass $actor,
        string $snapshotType,
        string $fromDate,
        string $toDate,
        ?string $reason = null,
    ): array {
        $filter = ReportFilter::fromInput($actor, [
            'from' => $fromDate,
            'to' => $toDate,
            'granularity' => $snapshotType === 'hourly' ? 'hourly' : 'daily',
        ]);

        $dataset = $this->reporting->collectFilteredDataset($filter);
        $summary = $this->reporting->computeSummary($dataset, $filter);

        return DB::transaction(function () use ($actor, $filter, $snapshotType, $summary, $reason): array {
            $revision = (int) DB::table('report_snapshots')
                ->where('organization_id', $filter->organizationId)
                ->where('snapshot_type', $snapshotType)
                ->where('period_from', $filter->fromDate)
                ->where('period_to', $filter->toDate)
                ->max('revision') + 1;

            $payloadJson = json_encode($summary, JSON_THROW_ON_ERROR);
            $hash = hash('sha256', implode('|', [
                $filter->organizationId,
                $snapshotType,
                $filter->fromDate,
                $filter->toDate,
                (string) $revision,
                $payloadJson,
            ]));

            $id = (string) Str::ulid();
            $createdAt = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');

            DB::table('report_snapshots')->insert([
                'id' => $id,
                'organization_id' => $filter->organizationId,
                'snapshot_type' => $snapshotType,
                'period_from' => $filter->fromDate,
                'period_to' => $filter->toDate,
                'timezone' => $filter->timezone,
                'revision' => $revision,
                'metrics' => $payloadJson,
                'immutable_hash' => $hash,
                'created_by' => $actor->id,
                'reason' => $reason,
                'created_at' => $createdAt,
            ]);

            return [
                'id' => $id,
                'snapshot_type' => $snapshotType,
                'period_from' => $filter->fromDate,
                'period_to' => $filter->toDate,
                'timezone' => $filter->timezone,
                'revision' => $revision,
                'immutable_hash' => $hash,
                'metrics' => $summary,
                'reason' => $reason,
                'created_at' => CarbonImmutable::parse($createdAt, 'UTC')->toIso8601String(),
            ];
        }, 3);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSnapshots(stdClass $actor, int $limit = 25): array
    {
        return DB::table('report_snapshots')
            ->where('organization_id', $actor->organization_id)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (stdClass $row): array => [
                'id' => $row->id,
                'snapshot_type' => $row->snapshot_type,
                'period_from' => $row->period_from,
                'period_to' => $row->period_to,
                'timezone' => $row->timezone,
                'revision' => (int) $row->revision,
                'immutable_hash' => $row->immutable_hash,
                'reason' => $row->reason,
                'metrics' => json_decode($row->metrics, true),
                'created_at' => CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRuns(stdClass $actor, int $limit = 20): array
    {
        return DB::table('report_rollup_runs')
            ->where('organization_id', $actor->organization_id)
            ->orderByDesc('started_at')
            ->limit($limit)
            ->get()
            ->map(fn (stdClass $row): array => [
                'id' => $row->id,
                'granularity' => $row->granularity,
                'bucket_from' => $row->bucket_from,
                'bucket_to' => $row->bucket_to,
                'status' => $row->status,
                'rows_written' => (int) $row->rows_written,
                'reason' => $row->reason,
                'error_message' => $row->error_message,
                'started_at' => CarbonImmutable::parse($row->started_at, 'UTC')->toIso8601String(),
                'finished_at' => $row->finished_at ? CarbonImmutable::parse($row->finished_at, 'UTC')->toIso8601String() : null,
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $dataset
     * @return list<array<string, mixed>>
     */
    private function aggregateBuckets(array $dataset, ReportFilter $filter, bool $hourly, string $computedAt): array
    {
        $buckets = [];
        $allLeadsById = $dataset['all_leads_by_id'];
        $leadAttr = $dataset['lead_attr'];
        $firstCalls = $dataset['first_call_by_lead'];

        $ensure = function (
            CarbonImmutable $local,
            ?string $branchId,
            ?string $teamId,
            ?string $employeeId,
            ?string $campaignId,
            ?string $sourceId,
            string $direction,
        ) use (&$buckets, $filter, $hourly, $computedAt): string {
            $localDate = $local->toDateString();
            $localHour = (int) $local->hour;
            $key = implode('|', [
                $localDate,
                $hourly ? (string) $localHour : 'day',
                $branchId ?? '',
                $teamId ?? '',
                $employeeId ?? '',
                $campaignId ?? '',
                $sourceId ?? '',
                $direction,
            ]);

            if (! isset($buckets[$key])) {
                $row = [
                    'id' => (string) Str::ulid(),
                    'organization_id' => $filter->organizationId,
                    'local_date' => $localDate,
                    'timezone' => $filter->timezone,
                    'branch_id_key' => $branchId ?? '',
                    'team_id_key' => $teamId ?? '',
                    'employee_id_key' => $employeeId ?? '',
                    'campaign_id_key' => $campaignId ?? '',
                    'source_id_key' => $sourceId ?? '',
                    'direction_key' => $direction,
                    'branch_id' => $branchId,
                    'team_id' => $teamId,
                    'employee_id' => $employeeId,
                    'campaign_id' => $campaignId,
                    'source_id' => $sourceId,
                    'call_count' => 0,
                    'answered_call_count' => 0,
                    'missed_call_count' => 0,
                    'failed_call_count' => 0,
                    'customer_talk_seconds' => 0,
                    'talk_sample_count' => 0,
                    'dispositions_total' => 0,
                    'dispositions_completed' => 0,
                    'leads_created' => 0,
                    'leads_converted' => 0,
                    'tasks_total' => 0,
                    'tasks_completed' => 0,
                    'rollup_version' => 1,
                    'computed_at' => $computedAt,
                ];
                if ($hourly) {
                    $row['local_hour'] = $localHour;
                    $row['bucket_start_utc'] = $local->startOfHour()->utc()->format('Y-m-d H:i:s.u');
                } else {
                    $row['total_talk_seconds'] = 0;
                    $row['tasks_overdue'] = 0;
                    $row['first_response_count'] = 0;
                    $row['first_response_total_seconds'] = 0;
                }
                $buckets[$key] = $row;
            }

            return $key;
        };

        foreach ($dataset['calls'] as $c) {
            $local = CarbonImmutable::parse($c->requested_at, 'UTC')->setTimezone($filter->timezone);
            $attr = $c->lead_id ? ($leadAttr[$c->lead_id] ?? []) : [];
            $k = $ensure($local, $c->branch_id, $c->team_id, $c->employee_id, $attr['campaign_id'] ?? null, $attr['source_id'] ?? null, $c->direction ?: 'outbound');
            $buckets[$k]['call_count']++;
            if ($c->connected_at !== null || $c->terminal_outcome === 'completed') {
                $buckets[$k]['answered_call_count']++;
                $dur = $c->customer_duration_seconds ?? $c->duration_seconds;
                if ($dur !== null) {
                    $buckets[$k]['customer_talk_seconds'] += (int) $dur;
                    $buckets[$k]['talk_sample_count']++;
                }
                if (! $hourly && $c->duration_seconds !== null) {
                    $buckets[$k]['total_talk_seconds'] += (int) $c->duration_seconds;
                }
            }
            if (in_array($c->terminal_outcome, ['missed', 'no_answer'], true)) {
                $buckets[$k]['missed_call_count']++;
            }
            if ($c->terminal_outcome === 'failed') {
                $buckets[$k]['failed_call_count']++;
            }
        }

        foreach ($dataset['leads'] as $l) {
            $local = CarbonImmutable::parse($l->created_at, 'UTC')->setTimezone($filter->timezone);
            $attr = $leadAttr[$l->id] ?? [];
            $k = $ensure($local, $l->branch_id, $l->team_id, $l->owner_id, $attr['campaign_id'] ?? null, $attr['source_id'] ?? null, 'all');
            $buckets[$k]['leads_created']++;
            if (! $hourly && isset($firstCalls[$l->id])) {
                $buckets[$k]['first_response_count']++;
                $buckets[$k]['first_response_total_seconds'] += max(
                    0,
                    CarbonImmutable::parse($l->created_at, 'UTC')->diffInSeconds(CarbonImmutable::parse($firstCalls[$l->id], 'UTC'), false)
                );
            }
        }

        foreach ($dataset['conversions'] as $conv) {
            $l = $allLeadsById->get($conv['lead_id']);
            if (! $l) {
                continue;
            }
            $local = CarbonImmutable::parse($conv['occurred_at'], 'UTC')->setTimezone($filter->timezone);
            $attr = $leadAttr[$l->id] ?? [];
            $k = $ensure($local, $l->branch_id, $l->team_id, $l->owner_id, $attr['campaign_id'] ?? null, $attr['source_id'] ?? null, 'all');
            $buckets[$k]['leads_converted']++;
        }

        foreach ($dataset['dispositions'] as $d) {
            $local = CarbonImmutable::parse($d->created_at, 'UTC')->setTimezone($filter->timezone);
            $attr = $d->lead_id ? ($leadAttr[$d->lead_id] ?? []) : [];
            $k = $ensure($local, $d->branch_id, $d->team_id, $d->accountable_employee_id, $attr['campaign_id'] ?? null, $attr['source_id'] ?? null, 'all');
            $buckets[$k]['dispositions_total']++;
            if ($d->status === 'completed') {
                $buckets[$k]['dispositions_completed']++;
            }
        }

        foreach ($dataset['tasks'] as $t) {
            $local = CarbonImmutable::parse($t->due_at, 'UTC')->setTimezone($filter->timezone);
            $attr = $t->lead_id ? ($leadAttr[$t->lead_id] ?? []) : [];
            $k = $ensure($local, $t->branch_id, $t->team_id, $t->assigned_employee_id, $attr['campaign_id'] ?? null, $attr['source_id'] ?? null, 'all');
            $buckets[$k]['tasks_total']++;
            if ($t->status === 'completed') {
                $buckets[$k]['tasks_completed']++;
            } elseif (! $hourly && in_array($t->status, ['open', 'escalated'], true) && CarbonImmutable::parse($t->due_at, 'UTC')->lt(CarbonImmutable::now('UTC'))) {
                $buckets[$k]['tasks_overdue']++;
            }
        }

        return array_values($buckets);
    }
}
