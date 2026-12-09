<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_contacts', fn (Blueprint $table) => $table->dateTime('erased_at', 6)->nullable());
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(1);
            $table->index(['owner_id', 'team_id']);
        });

        Schema::create('crm_lead_references', function (Blueprint $table): void {
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('reference', 120);
            $table->foreignUlid('lead_id')->constrained('crm_leads')->cascadeOnDelete();
            $table->unique(['branch_id', 'reference']);
        });

        Schema::create('crm_import_batches', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('created_by', 48);
            $table->foreign('created_by')->references('id')->on('employees');
            $table->uuid('request_id');
            $table->unique(['created_by', 'request_id']);
            $table->string('filename', 200);
            $table->string('format', 8);
            $table->unsignedBigInteger('size_bytes');
            $table->char('catalog_version', 64);
            $table->string('status', 16)->default('preview');
            $table->json('totals');
            $table->json('result')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('committed_at', 6)->nullable();
            $table->dateTime('expires_at', 6);
            $table->index(['organization_id', 'branch_id', 'created_at']);
        });

        Schema::create('crm_import_rows', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('batch_id')->constrained('crm_import_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->unique(['batch_id', 'row_number']);
            $table->string('status', 16);
            $table->json('errors')->nullable();
            $table->json('payload')->nullable();
            $table->text('encrypted_phone')->nullable();
            $table->foreignUlid('phone_index_id')->nullable()->constrained('crm_phone_index');
            $table->foreignUlid('contact_id')->nullable()->constrained('crm_contacts');
            $table->foreignUlid('lead_id')->nullable()->constrained('crm_leads');
            $table->uuid('request_id');
        });

        Schema::create('crm_assignments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('lead_id')->constrained('crm_leads')->cascadeOnDelete();
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('team_id', 48)->nullable();
            $table->foreign('team_id')->references('id')->on('teams');
            $table->string('employee_id', 48)->nullable();
            $table->foreign('employee_id')->references('id')->on('employees');
            $table->string('previous_employee_id', 48)->nullable();
            $table->string('actor_id', 48);
            $table->foreign('actor_id')->references('id')->on('employees');
            $table->string('rule', 24);
            $table->uuid('request_id');
            $table->unique(['lead_id', 'request_id']);
            $table->string('note', 500)->nullable();
            $table->dateTime('occurred_at', 6);
            $table->index(['employee_id', 'occurred_at']);
        });

        Schema::create('crm_assignment_cursors', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('scope', 100)->unique();
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('team_id', 48)->nullable();
            $table->foreign('team_id')->references('id')->on('teams');
            $table->string('last_employee_id', 48)->nullable();
        });

        Schema::create('crm_contact_preferences', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('purpose', 24);
            $table->string('state', 12);
            $table->string('source', 40);
            $table->string('evidence', 500)->nullable();
            $table->dateTime('effective_at', 6);
            $table->dateTime('expires_at', 6)->nullable();
            $table->unique(['contact_id', 'channel', 'purpose']);
        });

        Schema::create('crm_privacy_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('reference', 32)->unique();
            $table->string('kind', 16);
            $table->string('channel', 16);
            $table->foreignUlid('contact_id')->nullable()->constrained('crm_contacts');
            $table->string('subject_name', 150)->nullable();
            $table->foreignUlid('phone_index_id')->nullable()->constrained('crm_phone_index');
            $table->string('status', 16);
            $table->text('details')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->string('created_by', 48)->nullable();
            $table->string('decided_by', 48)->nullable();
            $table->dateTime('sla_due_at', 6);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->dateTime('fulfilled_at', 6)->nullable();
            $table->index(['organization_id', 'branch_id', 'status']);
        });

        Schema::create('crm_suppressions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->foreignUlid('phone_index_id')->constrained('crm_phone_index');
            $table->string('reason', 24);
            $table->string('source', 40);
            $table->foreignUlid('request_id')->nullable()->constrained('crm_privacy_requests');
            $table->dateTime('created_at', 6);
            $table->unique(['organization_id', 'phone_index_id']);
        });

        Schema::create('crm_privacy_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('request_id')->constrained('crm_privacy_requests')->cascadeOnDelete();
            $table->string('actor_id', 48)->nullable();
            $table->string('actor_name', 150);
            $table->string('kind', 32);
            $table->text('note')->nullable();
            $table->dateTime('occurred_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_privacy_events');
        Schema::dropIfExists('crm_privacy_requests');
        Schema::dropIfExists('crm_suppressions');
        Schema::dropIfExists('crm_contact_preferences');
        Schema::dropIfExists('crm_assignment_cursors');
        Schema::dropIfExists('crm_assignments');
        Schema::dropIfExists('crm_import_rows');
        Schema::dropIfExists('crm_import_batches');
        Schema::dropIfExists('crm_lead_references');
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->dropIndex(['owner_id', 'team_id']);
            $table->dropColumn('version');
        });
        Schema::table('crm_contacts', fn (Blueprint $table) => $table->dropColumn('erased_at'));
    }
};
