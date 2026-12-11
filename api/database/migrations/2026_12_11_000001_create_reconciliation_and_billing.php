<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_usage_records', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('provider', 32);
            $table->string('provider_account_key', 64);
            $table->string('provider_call_id', 120);
            $table->string('direction', 16)->default('outbound');
            $table->string('provider_status', 64);
            $table->dateTime('usage_period_start', 6);
            $table->dateTime('usage_period_end', 6);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->unsignedInteger('billable_duration_seconds')->nullable();
            $table->decimal('provider_cost', 12, 4)->nullable();
            $table->string('currency', 8)->nullable();
            $table->text('raw_payload_encrypted')->nullable();
            $table->string('source_batch_id', 64)->nullable();
            $table->dateTime('created_at', 6);

            $table->unique(['organization_id', 'provider', 'provider_account_key', 'provider_call_id'], 'provider_usage_org_call_unique');
            $table->index(['organization_id', 'usage_period_start']);
        });

        Schema::create('usage_reconciliations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->dateTime('usage_period_start', 6);
            $table->dateTime('usage_period_end', 6);
            $table->string('provider', 32);
            $table->string('provider_account_key', 64);
            $table->foreignUlid('call_session_id')->nullable()->constrained('call_sessions')->nullOnDelete();
            $table->foreignUlid('provider_usage_record_id')->nullable()->constrained('provider_usage_records')->nullOnDelete();
            $table->string('provider_call_id', 120)->nullable();
            $table->string('discrepancy_type', 32);
            $table->string('internal_direction', 16)->nullable();
            $table->string('provider_direction', 16)->nullable();
            $table->string('internal_status', 32)->nullable();
            $table->string('provider_status', 64)->nullable();
            $table->unsignedInteger('internal_duration_seconds')->nullable();
            $table->unsignedInteger('provider_duration_seconds')->nullable();
            $table->unsignedInteger('billable_duration_seconds')->nullable();
            $table->decimal('calculated_cost', 12, 4)->nullable();
            $table->decimal('provider_cost', 12, 4)->nullable();
            $table->string('resolution_status', 24)->default('unresolved');
            $table->string('resolution_note', 500)->nullable();
            $table->string('resolved_by', 48)->nullable();
            $table->dateTime('resolved_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index(['organization_id', 'discrepancy_type', 'resolution_status'], 'usage_recon_org_status_idx');
            $table->index(['organization_id', 'usage_period_start']);
        });

        Schema::create('provider_rate_cards', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('provider', 32);
            $table->string('provider_account_key', 64);
            $table->string('usage_category', 32);
            $table->decimal('rate_per_minute', 10, 4);
            $table->unsignedInteger('billing_unit_seconds')->default(60);
            $table->string('currency', 8)->default('INR');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->string('created_by', 48);
            $table->dateTime('created_at', 6);

            $table->index(['organization_id', 'provider', 'usage_category', 'active'], 'provider_rate_cards_lookup_idx');
        });

        Schema::create('billing_reconciliations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->date('billing_period_start');
            $table->date('billing_period_end');
            $table->string('provider', 32);
            $table->string('provider_account_key', 64);
            $table->string('usage_category', 32);
            $table->decimal('quantity', 14, 4);
            $table->string('rate_source', 32);
            $table->decimal('calculated_amount', 14, 4);
            $table->decimal('provider_reported_amount', 14, 4)->nullable();
            $table->decimal('variance', 14, 4)->nullable();
            $table->string('cost_basis', 24);
            $table->string('status', 24)->default('pending_review');
            $table->string('review_notes', 500)->nullable();
            $table->string('reviewed_by', 48)->nullable();
            $table->dateTime('reviewed_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index(['organization_id', 'billing_period_start', 'billing_period_end'], 'billing_recon_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_reconciliations');
        Schema::dropIfExists('provider_rate_cards');
        Schema::dropIfExists('usage_reconciliations');
        Schema::dropIfExists('provider_usage_records');
    }
};
