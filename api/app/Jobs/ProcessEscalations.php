<?php

namespace App\Jobs;

use App\Workflow\EscalationEngine;
use App\Workflow\WorkerStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessEscalations implements ShouldQueue
{
    use Queueable;

    public function handle(EscalationEngine $engine): void
    {
        WorkerStatus::started('notifications-escalate');
        $count = $engine->processEscalations();
        WorkerStatus::completed('notifications-escalate');

        if ($count > 0) {
            Log::info("Processed {$count} escalations");
        }
    }

    public function failed(Throwable $error): void
    {
        WorkerStatus::failed('notifications-escalate', $error);
    }
}
