<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_dispositions', function (Blueprint $table): void {
            $table->string('request_id', 64)->nullable();
            $table->ulid('lead_stage_id')->nullable();
            $table->foreignUlid('follow_up_task_id')->nullable()->constrained('tasks');
            $table->boolean('is_one_tap')->default(false);
        });

        Schema::create('call_disposition_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('call_disposition_id')->constrained('call_dispositions')->cascadeOnDelete();
            $table->foreignUlid('call_session_id')->constrained('call_sessions')->cascadeOnDelete();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('actor_employee_id', 48);
            $table->foreign('actor_employee_id')->references('id')->on('employees');
            $table->string('actor_role', 32);
            $table->string('kind', 32);
            $table->string('request_id', 64)->nullable();
            $table->string('outcome_label', 120)->nullable();
            $table->ulid('catalog_item_id')->nullable();
            $table->unsignedInteger('catalog_revision')->nullable();
            $table->text('notes')->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('snapshot')->nullable();
            $table->dateTime('occurred_at', 6);

            $table->unique(['call_disposition_id', 'request_id'], 'call_disp_events_idempotency_unique');
            $table->index(['call_disposition_id', 'occurred_at'], 'call_disp_events_history_index');
        });

        Schema::table('crm_contacts', function (Blueprint $table): void {
            $table->string('dnd_status', 24)->nullable();
            $table->dateTime('dnd_checked_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crm_contacts', function (Blueprint $table): void {
            $table->dropColumn(['dnd_status', 'dnd_checked_at']);
        });
        Schema::dropIfExists('call_disposition_events');
        Schema::table('call_dispositions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('follow_up_task_id');
            $table->dropColumn(['request_id', 'lead_stage_id', 'is_one_tap']);
        });
    }
};
