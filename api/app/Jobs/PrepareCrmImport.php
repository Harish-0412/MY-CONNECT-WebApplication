<?php

namespace App\Jobs;

use App\Crm\LeadImports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class PrepareCrmImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [5, 15];

    public function __construct(public string $batch, public int $revision) {}

    public function handle(LeadImports $imports): void
    {
        $imports->preview($this->batch, $this->revision);
    }

    public function failed(?Throwable $exception): void
    {
        app(LeadImports::class)->fail($this->batch, $this->revision, 'The preview could not be prepared. Try refreshing it.');
    }
}
