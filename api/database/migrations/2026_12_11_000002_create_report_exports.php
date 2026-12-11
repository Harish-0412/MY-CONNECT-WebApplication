<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_exports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('requested_by_employee_id', 48);
            $table->foreign('requested_by_employee_id')->references('id')->on('employees');
            $table->string('actor_role', 24);
            $table->string('actor_branch_id', 48)->nullable();
            $table->string('actor_team_id', 48)->nullable();
            $table->string('dashboard_type', 24);
            $table->string('format', 8);
            $table->json('filters');
            $table->string('status', 24)->default('queued');
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('max_rows')->default(5000);
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('storage_disk', 32)->nullable();
            $table->string('storage_key', 255)->nullable();
            $table->char('checksum_sha256', 64)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->dateTime('expires_at', 6)->nullable();
            $table->dateTime('completed_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->index(['organization_id', 'requested_by_employee_id', 'created_at'], 'report_exports_actor_idx');
            $table->index(['status', 'expires_at']);
        });

        Schema::create('report_export_audit_logs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('report_export_id')->constrained('report_exports')->cascadeOnDelete();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('actor_employee_id', 48);
            $table->string('actor_role', 24);
            $table->string('action', 24);
            $table->string('ip_address', 64)->nullable();
            $table->dateTime('created_at', 6);

            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_export_audit_logs');
        Schema::dropIfExists('report_exports');
    }
};
