<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workforce_events', function (Blueprint $table): void {
            $table->id();
            $table->ulid('event_key')->unique();
            $table->string('organization_id', 48);
            $table->string('employee_id', 48);
            $table->string('previous_branch_id', 48)->nullable();
            $table->string('previous_team_id', 48)->nullable();
            $table->string('next_branch_id', 48)->nullable();
            $table->string('next_team_id', 48)->nullable();
            $table->string('type', 48);
            $table->json('payload');
            $table->dateTime('occurred_at', 6);
            $table->index(['organization_id', 'id']);
        });

        // Scope and actor identifiers are snapshots, independent of current memberships.
        Schema::create('privileged_audit', function (Blueprint $table): void {
            $table->id();
            $table->ulid('entry_key')->unique();
            $table->string('organization_id', 48);
            $table->string('branch_id', 48)->nullable();
            $table->string('team_id', 48)->nullable();
            $table->string('actor_employee_id', 48)->nullable();
            $table->string('actor_role', 24)->nullable();
            $table->string('target_employee_id', 48);
            $table->string('action', 64);
            $table->string('reason', 500);
            $table->dateTime('occurred_at', 6);
            $table->index(['organization_id', 'id']);
            $table->index(['organization_id', 'target_employee_id', 'id'], 'privileged_audit_target');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('privileged_audit');
        Schema::dropIfExists('workforce_events');
    }
};
