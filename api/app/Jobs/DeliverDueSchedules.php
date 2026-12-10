<?php

namespace App\Jobs;

use App\Workflow\ScheduleService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DeliverDueSchedules implements ShouldQueue
{
    use Queueable;

    public function handle(ScheduleService $schedules): void
    {
        $schedules->deliverDue();
    }
}
