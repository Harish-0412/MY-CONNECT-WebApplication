<?php

namespace App\Jobs;

use App\Workflow\TaskWorkflow;
use App\Workflow\WorkerStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class DeliverTaskReminders implements ShouldQueue
{
    use Queueable;

    public function handle(TaskWorkflow $workflow): void
    {
        WorkerStatus::started('tasks-remind');
        $workflow->sendDueReminders();
        WorkerStatus::completed('tasks-remind');
    }

    public function failed(Throwable $error): void
    {
        WorkerStatus::failed('tasks-remind', $error);
    }
}
