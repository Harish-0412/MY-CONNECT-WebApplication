<?php

use App\Workflow\LegacyScheduleBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reminder_schedules', function (Blueprint $table): void {
            $table->string('timezone', 64)->nullable();
        });

        app(LegacyScheduleBackfill::class)->run();
    }

    public function down(): void
    {
        Schema::table('reminder_schedules', function (Blueprint $table): void {
            $table->dropColumn('timezone');
        });
    }
};
