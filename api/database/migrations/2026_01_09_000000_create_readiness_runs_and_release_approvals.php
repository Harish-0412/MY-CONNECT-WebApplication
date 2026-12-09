<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('readiness_runs', function (Blueprint $table): void {
            $table->id();
            $table->ulid('run_key')->unique();
            $table->string('organization_id', 48)->nullable();
            $table->string('actor_employee_id', 48)->nullable();
            $table->string('status', 16);
            $table->string('environment', 24)->nullable();
            $table->dateTime('started_at', 6);
            $table->dateTime('finished_at', 6)->nullable();
            $table->index(['organization_id', 'id']);
        });

        // Each row keeps the live evidence of one check for one run.
        Schema::create('readiness_checks', function (Blueprint $table): void {
            $table->id();
            $table->string('run_key', 26);
            $table->string('check_key', 64);
            $table->string('label', 120);
            $table->string('status', 16);
            $table->string('detail', 500);
            $table->unsignedInteger('latency_ms')->nullable();
            $table->dateTime('checked_at', 6);
            $table->unique(['run_key', 'check_key']);
        });

        // Super Admin decisions for branch routing and privacy fulfilment.
        Schema::create('release_approvals', function (Blueprint $table): void {
            $table->id();
            $table->ulid('approval_key')->unique();
            $table->string('organization_id', 48);
            $table->string('scope', 32);
            $table->string('decision', 16);
            $table->string('reference', 200);
            $table->string('note', 500)->nullable();
            $table->string('approver_employee_id', 48);
            $table->string('approver_role', 24);
            $table->dateTime('decided_at', 6);
            $table->index(['organization_id', 'scope', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('release_approvals');
        Schema::dropIfExists('readiness_checks');
        Schema::dropIfExists('readiness_runs');
    }
};
