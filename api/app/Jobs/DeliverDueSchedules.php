<?php

namespace App\Jobs;

use App\Workflow\ScheduleService;
use App\Workflow\WorkerStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class DeliverDueSchedules implements ShouldQueue
{
    use Queueable;

    public function handle(ScheduleService $schedules): void
    {
        WorkerStatus::started('schedules-deliver');
        $schedules->deliverDue();
        WorkerStatus::completed('schedules-deliver');
    }

    public function failed(Throwable $error): void
    {
        WorkerStatus::failed('schedules-deliver', $error);
    }
}
