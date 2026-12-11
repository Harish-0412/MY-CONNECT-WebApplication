<?php

namespace App\Jobs;

use App\Reporting\RollupService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class BuildReportRollups implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public ?string $organizationId = null,
        public ?string $fromDate = null,
        public ?string $toDate = null,
        public string $granularity = 'both',
        public ?string $reason = 'scheduled',
    ) {}

    public function handle(RollupService $rollups): void
    {
        $orgs = DB::table('organizations')
            ->when($this->organizationId !== null, fn ($q) => $q->where('id', $this->organizationId))
            ->get(['id', 'timezone']);

        foreach ($orgs as $org) {
            $tz = $org->timezone ?: 'UTC';
            $today = CarbonImmutable::now($tz)->toDateString();
            $from = $this->fromDate ?? CarbonImmutable::now($tz)->subDay()->toDateString();
            $to = $this->toDate ?? $today;

            $rollups->rebuild($org->id, $from, $to, $this->granularity, null, $this->reason);
        }
    }
}
