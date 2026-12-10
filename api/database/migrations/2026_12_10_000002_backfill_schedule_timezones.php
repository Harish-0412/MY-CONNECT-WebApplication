<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reminder_schedules', function (Blueprint $table): void {
            $table->string('timezone', 64)->nullable();
        });

        DB::table('reminder_schedules')->orderBy('id')->chunkById(100, function ($schedules): void {
            foreach ($schedules as $schedule) {
                $timezone = DB::table('organizations')->where('id', $schedule->organization_id)->value('timezone');
                DB::table('reminder_schedules')->where('id', $schedule->id)->update([
                    'timezone' => $timezone,
                    'status' => $schedule->recipient_employee_id === null ? 'paused' : $schedule->status,
                    'next_run_at' => $schedule->recipient_employee_id === null ? null : ($schedule->next_run_at ?? $schedule->starts_at),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('reminder_schedules', function (Blueprint $table): void {
            $table->dropColumn('timezone');
        });
    }
};
