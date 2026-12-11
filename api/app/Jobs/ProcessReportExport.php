<?php

namespace App\Jobs;

use App\Reporting\ReportExportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessReportExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $exportId) {}

    public function handle(ReportExportService $exports): void
    {
        $exports->processExport($this->exportId);
    }
}
