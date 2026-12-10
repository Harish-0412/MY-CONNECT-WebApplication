<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reminder_schedules', function (Blueprint $table): void {
            $table->string('recipient_employee_id', 48)->nullable();
            $table->timestamp('next_run_at')->nullable()->index();
            $table->timestamp('last_run_at')->nullable();
        });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->timestamp('scheduled_for')->nullable();
            $table->unique(['related_type', 'related_id', 'scheduled_for', 'recipient_employee_id'], 'notification_schedule_occurrence_unique');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropUnique('notification_schedule_occurrence_unique');
            $table->dropColumn('scheduled_for');
        });
        Schema::table('reminder_schedules', function (Blueprint $table): void {
            $table->dropColumn(['recipient_employee_id', 'next_run_at', 'last_run_at']);
        });
    }
};
