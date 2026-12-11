<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_rollup_daily', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->date('local_date');
            $table->string('timezone', 64);
            $table->string('branch_id_key', 48)->default('');
            $table->string('team_id_key', 48)->default('');
            $table->string('employee_id_key', 48)->default('');
            $table->string('campaign_id_key', 48)->default('');
            $table->string('source_id_key', 48)->default('');
            $table->string('direction_key', 16)->default('outbound');
            $table->string('branch_id', 48)->nullable();
            $table->string('team_id', 48)->nullable();
            $table->string('employee_id', 48)->nullable();
            $table->string('campaign_id', 48)->nullable();
            $table->string('source_id', 48)->nullable();
            $table->unsignedInteger('call_count')->default(0);
            $table->unsignedInteger('answered_call_count')->default(0);
            $table->unsignedInteger('missed_call_count')->default(0);
            $table->unsignedInteger('failed_call_count')->default(0);
            $table->unsignedBigInteger('total_talk_seconds')->default(0);
            $table->unsignedBigInteger('customer_talk_seconds')->default(0);
            $table->unsignedInteger('talk_sample_count')->default(0);
            $table->unsignedInteger('dispositions_total')->default(0);
            $table->unsignedInteger('dispositions_completed')->default(0);
            $table->unsignedInteger('leads_created')->default(0);
            $table->unsignedInteger('leads_converted')->default(0);
            $table->unsignedInteger('tasks_total')->default(0);
            $table->unsignedInteger('tasks_completed')->default(0);
            $table->unsignedInteger('tasks_overdue')->default(0);
            $table->unsignedInteger('first_response_count')->default(0);
            $table->unsignedBigInteger('first_response_total_seconds')->default(0);
            $table->unsignedInteger('rollup_version')->default(1);
            $table->dateTime('computed_at', 6);

            $table->unique([
                'organization_id', 'local_date', 'branch_id_key', 'team_id_key',
                'employee_id_key', 'campaign_id_key', 'source_id_key', 'direction_key',
            ], 'report_rollup_daily_grain_unique');
            $table->index(['organization_id', 'local_date']);
            $table->index(['organization_id', 'branch_id', 'local_date']);
            $table->index(['organization_id', 'employee_id', 'local_date']);
        });

        Schema::create('report_rollup_hourly', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->date('local_date');
            $table->unsignedTinyInteger('local_hour');
            $table->dateTime('bucket_start_utc', 6);
            $table->string('timezone', 64);
            $table->string('branch_id_key', 48)->default('');
            $table->string('team_id_key', 48)->default('');
            $table->string('employee_id_key', 48)->default('');
            $table->string('campaign_id_key', 48)->default('');
            $table->string('source_id_key', 48)->default('');
            $table->string('direction_key', 16)->default('outbound');
            $table->string('branch_id', 48)->nullable();
            $table->string('team_id', 48)->nullable();
            $table->string('employee_id', 48)->nullable();
            $table->string('campaign_id', 48)->nullable();
            $table->string('source_id', 48)->nullable();
            $table->unsignedInteger('call_count')->default(0);
            $table->unsignedInteger('answered_call_count')->default(0);
            $table->unsignedInteger('missed_call_count')->default(0);
            $table->unsignedInteger('failed_call_count')->default(0);
            $table->unsignedBigInteger('customer_talk_seconds')->default(0);
            $table->unsignedInteger('talk_sample_count')->default(0);
            $table->unsignedInteger('dispositions_total')->default(0);
            $table->unsignedInteger('dispositions_completed')->default(0);
            $table->unsignedInteger('leads_created')->default(0);
            $table->unsignedInteger('leads_converted')->default(0);
            $table->unsignedInteger('tasks_total')->default(0);
            $table->unsignedInteger('tasks_completed')->default(0);
            $table->unsignedInteger('rollup_version')->default(1);
            $table->dateTime('computed_at', 6);

            $table->unique([
                'organization_id', 'local_date', 'local_hour', 'branch_id_key', 'team_id_key',
                'employee_id_key', 'campaign_id_key', 'source_id_key', 'direction_key',
            ], 'report_rollup_hourly_grain_unique');
            $table->index(['organization_id', 'local_date', 'local_hour'], 'report_rollup_hourly_org_hour_idx');
        });

        Schema::create('report_snapshots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('snapshot_type', 24);
            $table->date('period_from');
            $table->date('period_to');
            $table->string('timezone', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->json('metrics');
            $table->char('immutable_hash', 64);
            $table->string('created_by', 48)->nullable();
            $table->string('reason', 500)->nullable();
            $table->dateTime('created_at', 6);

            $table->index(['organization_id', 'snapshot_type', 'period_from', 'period_to'], 'report_snapshots_period_idx');
        });

        Schema::create('report_rollup_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('granularity', 16);
            $table->date('bucket_from');
            $table->date('bucket_to');
            $table->string('status', 24);
            $table->string('triggered_by', 48)->nullable();
            $table->string('reason', 500)->nullable();
            $table->unsignedInteger('rows_written')->default(0);
            $table->string('error_message', 500)->nullable();
            $table->dateTime('started_at', 6);
            $table->dateTime('finished_at', 6)->nullable();

            $table->index(['organization_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_rollup_runs');
        Schema::dropIfExists('report_snapshots');
        Schema::dropIfExists('report_rollup_hourly');
        Schema::dropIfExists('report_rollup_daily');
    }
};
