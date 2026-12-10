<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_sessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('team_id', 48)->nullable();
            $table->foreign('team_id')->references('id')->on('teams');
            $table->string('employee_id', 48)->nullable();
            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreignUlid('lead_id')->nullable()->constrained('crm_leads');
            $table->foreignUlid('contact_id')->nullable()->constrained('crm_contacts');
            $table->foreignUlid('phone_index_id')->nullable()->constrained('crm_phone_index');
            $table->string('direction', 16);
            $table->string('purpose', 32);
            $table->string('provider', 32);
            $table->string('provider_account_key', 64);
            $table->string('provider_call_id', 120)->nullable();
            $table->string('request_id', 64);
            $table->string('public_identity', 32)->nullable();
            $table->string('destination_masked', 32)->nullable();
            $table->text('encrypted_destination')->nullable();
            $table->string('state', 24);
            $table->string('terminal_outcome', 32)->nullable();
            $table->string('provider_status', 64)->nullable();
            $table->dateTime('requested_at', 6);
            $table->dateTime('ringing_at', 6)->nullable();
            $table->dateTime('connected_at', 6)->nullable();
            $table->dateTime('ended_at', 6)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedInteger('customer_duration_seconds')->nullable();
            $table->boolean('recording_eligible')->default(false);
            $table->unsignedInteger('reconcile_attempts')->default(0);
            $table->dateTime('last_event_at', 6)->nullable();
            $table->json('metadata')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(['organization_id', 'request_id']);
            $table->unique(['provider', 'provider_account_key', 'provider_call_id'], 'call_sessions_provider_call_unique');
            $table->index(['organization_id', 'branch_id', 'state']);
            $table->index(['employee_id', 'state']);
            $table->index(['state', 'requested_at']);
        });

        Schema::create('call_legs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('call_session_id')->constrained('call_sessions')->cascadeOnDelete();
            $table->string('provider_leg_id', 120)->nullable();
            $table->string('role', 24);
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('team_id', 48)->nullable();
            $table->foreign('team_id')->references('id')->on('teams');
            $table->string('employee_id', 48)->nullable();
            $table->foreign('employee_id')->references('id')->on('employees');
            $table->string('endpoint_masked', 64)->nullable();
            $table->unsignedInteger('transfer_order')->default(0);
            $table->string('state', 24);
            $table->string('terminal_outcome', 32)->nullable();
            $table->boolean('disposition_candidate')->default(false);
            $table->dateTime('started_at', 6)->nullable();
            $table->dateTime('ringing_at', 6)->nullable();
            $table->dateTime('connected_at', 6)->nullable();
            $table->dateTime('ended_at', 6)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();

            $table->unique(['call_session_id', 'provider_leg_id'], 'call_legs_session_provider_unique');
            $table->index(['call_session_id', 'transfer_order']);
        });

        Schema::create('provider_event_inbox', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('provider', 32);
            $table->string('provider_account_key', 64);
            $table->string('event_key', 160);
            $table->string('provider_call_id', 120)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->string('event_type', 48);
            $table->longText('payload_encrypted');
            $table->json('headers_summary')->nullable();
            $table->string('processing_status', 24)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->dateTime('occurred_at', 6)->nullable();
            $table->dateTime('received_at', 6);
            $table->dateTime('processed_at', 6)->nullable();
            $table->dateTime('expires_at', 6)->nullable();

            $table->unique(['provider', 'provider_account_key', 'event_key'], 'provider_inbox_dedupe_unique');
            $table->index(['processing_status', 'received_at']);
            $table->index(['provider_call_id']);
        });

        Schema::create('call_admissions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('employee_id', 48);
            $table->foreign('employee_id')->references('id')->on('employees');
            $table->foreignUlid('lead_id')->nullable()->constrained('crm_leads');
            $table->foreignUlid('phone_index_id')->nullable()->constrained('crm_phone_index');
            $table->foreignUlid('call_session_id')->nullable()->constrained('call_sessions');
            $table->string('request_id', 64);
            $table->string('status', 24);
            $table->date('local_day');
            $table->string('rejection_code', 64)->nullable();
            $table->dateTime('reserved_at', 6);
            $table->dateTime('released_at', 6)->nullable();

            $table->unique(['organization_id', 'request_id']);
            $table->index(['employee_id', 'status']);
            $table->index(['lead_id', 'status']);
            $table->index(['phone_index_id', 'status']);
            $table->index(['organization_id', 'local_day']);
        });

        Schema::create('call_dispositions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('call_session_id')->unique()->constrained('call_sessions')->cascadeOnDelete();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('team_id', 48)->nullable();
            $table->foreign('team_id')->references('id')->on('teams');
            $table->string('accountable_employee_id', 48)->nullable();
            $table->foreign('accountable_employee_id')->references('id')->on('employees');
            $table->string('resolved_by_employee_id', 48)->nullable();
            $table->foreign('resolved_by_employee_id')->references('id')->on('employees');
            $table->string('status', 24);
            $table->string('technical_outcome', 32);
            $table->ulid('catalog_item_id')->nullable();
            $table->unsignedInteger('catalog_revision')->nullable();
            $table->string('outcome_label', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('resolution_reason', 500)->nullable();
            $table->dateTime('due_at', 6)->nullable();
            $table->dateTime('resolved_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index(['accountable_employee_id', 'status']);
            $table->index(['branch_id', 'status']);
        });

        Schema::create('tasks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('team_id', 48)->nullable();
            $table->foreign('team_id')->references('id')->on('teams');
            $table->string('assigned_employee_id', 48)->nullable();
            $table->foreign('assigned_employee_id')->references('id')->on('employees');
            $table->foreignUlid('lead_id')->nullable()->constrained('crm_leads');
            $table->foreignUlid('contact_id')->nullable()->constrained('crm_contacts');
            $table->foreignUlid('call_session_id')->nullable()->constrained('call_sessions');
            $table->string('kind', 32);
            $table->string('dedupe_key', 120)->nullable()->unique();
            $table->string('title', 180);
            $table->string('status', 24);
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('due_at', 6);
            $table->dateTime('sla_due_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index(['organization_id', 'branch_id', 'status', 'due_at']);
            $table->index(['assigned_employee_id', 'status']);
        });

        Schema::create('call_recordings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('call_session_id')->unique()->constrained('call_sessions')->cascadeOnDelete();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->text('provider_recording_ref')->nullable();
            $table->boolean('notice_played')->default(false);
            $table->string('policy_version', 64)->nullable();
            $table->string('eligibility_status', 24);
            $table->string('storage_disk', 32)->nullable();
            $table->string('storage_key', 255)->nullable();
            $table->char('checksum_sha256', 64)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('provider_cleanup_status', 24)->default('pending');
            $table->boolean('legal_hold')->default(false);
            $table->dateTime('expires_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index(['organization_id', 'eligibility_status']);
        });

        Schema::create('recording_access_logs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('recording_id')->constrained('call_recordings')->cascadeOnDelete();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('actor_employee_id', 48);
            $table->foreign('actor_employee_id')->references('id')->on('employees');
            $table->string('actor_role', 32);
            $table->string('action', 32);
            $table->string('reason', 500);
            $table->dateTime('accessed_at', 6);

            $table->index(['organization_id', 'accessed_at']);
        });

        Schema::create('employee_availability', function (Blueprint $table): void {
            $table->string('employee_id', 48)->primary();
            $table->foreign('employee_id')->references('id')->on('employees')->cascadeOnDelete();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('status', 24);
            $table->dateTime('heartbeat_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index(['organization_id', 'branch_id', 'status']);
        });

        Schema::create('routing_schedules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('name', 120);
            $table->string('timezone', 64);
            $table->json('weekly_hours');
            $table->string('after_hours_mode', 32)->default('voicemail');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('active')->default(true);
            $table->dateTime('updated_at', 6);

            $table->index(['organization_id', 'branch_id', 'active']);
        });

        Schema::create('routing_holidays', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->date('holiday_date');
            $table->string('name', 120);
            $table->boolean('closed_all_day')->default(true);

            $table->unique(['organization_id', 'branch_id', 'holiday_date'], 'routing_holidays_org_branch_date_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('routing_holidays');
        Schema::dropIfExists('routing_schedules');
        Schema::dropIfExists('employee_availability');
        Schema::dropIfExists('recording_access_logs');
        Schema::dropIfExists('call_recordings');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('call_dispositions');
        Schema::dropIfExists('call_admissions');
        Schema::dropIfExists('provider_event_inbox');
        Schema::dropIfExists('call_legs');
        Schema::dropIfExists('call_sessions');
    }
};
