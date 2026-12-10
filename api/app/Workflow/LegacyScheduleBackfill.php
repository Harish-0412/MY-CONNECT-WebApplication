<?php

namespace App\Workflow;

use Illuminate\Support\Facades\DB;

final class LegacyScheduleBackfill
{
    public function run(): int
    {
        $updated = 0;
        DB::table('reminder_schedules')->orderBy('id')->chunkById(100, function ($schedules) use (&$updated): void {
            foreach ($schedules as $schedule) {
                $timezone = $schedule->timezone ?? DB::table('organizations')
                    ->where('id', $schedule->organization_id)->value('timezone');
                $needsRepair = $schedule->recipient_employee_id === null;
                $runnable = in_array($schedule->status, ['active', 'paused'], true);
                DB::table('reminder_schedules')->where('id', $schedule->id)->update([
                    'timezone' => $timezone,
                    'status' => $needsRepair ? 'paused' : $schedule->status,
                    'next_run_at' => $needsRepair || ! $runnable ? null : ($schedule->next_run_at ?? $schedule->starts_at),
                ]);
                $updated++;
            }
        });

        return $updated;
    }
}
