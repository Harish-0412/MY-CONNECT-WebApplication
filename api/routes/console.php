<?php

use App\Crm\ContactPhones;
use App\Jobs\BuildReportRollups;
use App\Jobs\DeliverDueSchedules;
use App\Jobs\DeliverTaskReminders;
use App\Jobs\InfrastructureProbe;
use App\Jobs\ProcessEscalations;
use App\Jobs\ProcessNotificationRetries;
use App\Jobs\ReconcileStaleCalls;
use App\Telephony\CallLifecycleService;
use App\Telephony\FakeProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/workforce.php';

Artisan::command('crm:reindex-phones {organization}', function (ContactPhones $phones): void {
    $count = $phones->reindex($this->argument('organization'));
    $this->info("Updated {$count} branch contacts.");
})->purpose('Rebuild one organization’s private phone index using the configured key version');

Schedule::call(fn () => Cache::put('phase0:scheduler', now()->toIso8601String(), now()->addMinutes(3)))
    ->name('phase0-scheduler-heartbeat')->everyMinute();

Schedule::job(new ReconcileStaleCalls)->name('telephony-reconcile-stale-calls')->everyMinute();

Artisan::command('telephony:reconcile {--limit=50}', function (CallLifecycleService $lifecycle): int {
    $result = $lifecycle->reconcileStaleCalls((int) $this->option('limit'));
    $this->info("Checked {$result['checked']}, reconciled {$result['reconciled']}, uncertain {$result['uncertain']}.");

    return 0;
})->purpose('Reconcile stale non-terminal call sessions with the active telephony provider');

Schedule::job(new ProcessNotificationRetries)->name('notifications-retry')->everyMinute();
Schedule::job(new DeliverDueSchedules)->name('schedules-deliver')->everyMinute()->withoutOverlapping();
Schedule::job(new DeliverTaskReminders)->name('tasks-remind')->everyMinute()->withoutOverlapping();
Schedule::job(new ProcessEscalations)->name('notifications-escalate')->everyFiveMinutes();
Schedule::job(new BuildReportRollups(granularity: 'hourly', reason: 'scheduled_hourly'))->name('reports-rollup-hourly')->hourly()->withoutOverlapping();
Schedule::job(new BuildReportRollups(granularity: 'daily', reason: 'scheduled_daily'))->name('reports-rollup-daily')->dailyAt('00:15')->withoutOverlapping();

Artisan::command('reports:rollup {organization} {from} {to} {--granularity=both} {--reason=cli}', function (\App\Reporting\RollupService $rollups): int {
    $result = $rollups->rebuild(
        (string) $this->argument('organization'),
        (string) $this->argument('from'),
        (string) $this->argument('to'),
        (string) $this->option('granularity'),
        null,
        (string) $this->option('reason'),
    );
    $this->info("Rollup {$result['run_id']} {$result['status']}: {$result['rows_written']} rows written.");

    return 0;
})->purpose('Idempotently build or rebuild Tier 5 daily and hourly reporting rollups');

Artisan::command('phase0:check', function (): int {
    DB::select('select 1');
    $this->info('Database reachable');
    $id = (string) Str::uuid();
    $object = "phase0/{$id}.txt";
    $disk = Storage::disk(config('filesystems.default'));
    if (! $disk->put($object, $id, ['visibility' => 'private'])) {
        $this->error('Could not write the object storage probe.');

        return 1;
    }
    try {
        $matched = $disk->get($object) === $id;
    } finally {
        $removed = $disk->delete($object);
    }
    if (! $matched || ! $removed) {
        $this->error($matched ? "Could not delete the object storage probe: {$object}" : 'Could not read the object storage probe.');

        return 1;
    }
    $this->info('Object storage write, read and delete succeeded');

    $key = "phase0:queue:{$id}";
    InfrastructureProbe::dispatch($key);
    for ($attempt = 0; $attempt < 20; $attempt++) {
        if (Cache::pull($key) === true) {
            $this->info('Worker processed the queue probe');
            if (Cache::get('phase0:scheduler') !== null) {
                $this->info('Scheduler heartbeat found');

                return 0;
            }
            $this->error('No scheduler heartbeat found. Allow up to one minute after startup.');

            return 1;
        }
        sleep(1);
    }
    $this->error('The worker did not process the probe within 20 seconds.');

    return 1;
})->purpose('Verify the database, storage, queue worker, and scheduler');

Artisan::command('phase0:fake-proof', function (FakeProvider $provider): int {
    if (! app()->environment(['local', 'testing'])) {
        $this->error('The fake proof uses the local fixture.');

        return 1;
    }
    $fixture = json_decode(file_get_contents(base_path('../fixtures/phase0.json')), true, flags: JSON_THROW_ON_ERROR);
    $failed = false;
    foreach ($fixture['routing_cases'] as $case) {
        $route = $provider->route($case['phone'], $case['selected_branch_id'] ?? null, $case['app_available'] ?? true);
        $passed = $route === $case['expected'];
        $failed = $failed || ! $passed;
        $status = $passed ? 'pass' : 'failed';
        $this->line("{$case['id']} {$status} ".json_encode($route, JSON_THROW_ON_ERROR));
    }
    $this->line('Synthetic event types: '.implode(', ', array_column($provider->events(), 'type')));

    return $failed ? 1 : 0;
})->purpose('Replay the synthetic call routing and event fixture without dialing');
