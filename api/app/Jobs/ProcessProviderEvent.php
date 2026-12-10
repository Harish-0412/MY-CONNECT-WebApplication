<?php

namespace App\Jobs;

use App\Telephony\CallLifecycleService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessProviderEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $inboxId) {}

    public function handle(CallLifecycleService $lifecycle): void
    {
        $lifecycle->processInboxItem($this->inboxId);
    }
}
