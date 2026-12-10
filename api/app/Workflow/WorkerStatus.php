<?php

namespace App\Workflow;

use Illuminate\Support\Facades\DB;
use Throwable;

final class WorkerStatus
{
    public static function started(string $job): void
    {
        DB::table('workflow_worker_status')->upsert([[
            'job' => $job, 'last_started_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]], ['job'], ['last_started_at']);
    }

    public static function completed(string $job): void
    {
        DB::table('workflow_worker_status')->upsert([[
            'job' => $job, 'last_completed_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]], ['job'], ['last_completed_at']);
    }

    public static function failed(string $job, Throwable $error): void
    {
        DB::transaction(function () use ($job, $error): void {
            $row = DB::table('workflow_worker_status')->where('job', $job)->lockForUpdate()->first();
            DB::table('workflow_worker_status')->updateOrInsert(['job' => $job], [
                'last_failed_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'failure_count' => ($row->failure_count ?? 0) + 1,
                'last_error_type' => mb_substr($error::class, 0, 255),
            ]);
        }, 3);
    }
}
