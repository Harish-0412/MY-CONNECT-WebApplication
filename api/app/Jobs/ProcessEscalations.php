<?php

namespace App\Jobs;

use App\Workflow\EscalationEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ProcessEscalations implements ShouldQueue
{
    use Queueable;

    public function handle(EscalationEngine $engine): void
    {
        $count = $engine->processEscalations();

        if ($count > 0) {
            Log::info("Processed {$count} escalations");
        }
    }
}
