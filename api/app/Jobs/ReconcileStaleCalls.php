<?php

namespace App\Jobs;

use App\Telephony\CallLifecycleService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ReconcileStaleCalls implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $limit = 50) {}

    public function handle(CallLifecycleService $lifecycle): void
    {
        $lifecycle->reconcileStaleCalls($this->limit);
    }
}
