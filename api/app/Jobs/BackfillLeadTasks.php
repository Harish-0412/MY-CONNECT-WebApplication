<?php

namespace App\Jobs;

use App\Workflow\TaskWorkflow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class BackfillLeadTasks implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $organizationId, public ?string $branchId) {}

    public function handle(TaskWorkflow $workflow): void
    {
        $workflow->backfillLeads($this->organizationId, $this->branchId);
    }
}
