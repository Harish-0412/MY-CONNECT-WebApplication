<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->json('restrictions')->nullable();
            $table->json('access_points')->nullable();
        });

        Schema::create('organization_import_batches', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('created_by', 48);
            $table->foreign('created_by')->references('id')->on('employees');
            $table->uuid('request_id');
            $table->unique(['created_by', 'request_id']);
            $table->string('filename', 200);
            $table->string('format', 8);
            $table->unsignedBigInteger('size_bytes');
            $table->string('status', 16)->default('preview');
            $table->json('totals');
            $table->json('summary')->nullable();
            $table->json('result')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('committed_at', 6)->nullable();
            $table->dateTime('expires_at', 6);
            $table->index(['organization_id', 'created_at']);
        });

        Schema::create('organization_import_rows', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('batch_id')->constrained('organization_import_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->unique(['batch_id', 'row_number']);
            $table->string('status', 16);
            $table->string('action', 24);
            $table->json('errors')->nullable();
            $table->json('payload')->nullable();
            $table->string('employee_id', 48)->nullable();
            $table->string('branch_id', 48)->nullable();
            $table->string('department_id', 48)->nullable();
            $table->string('team_id', 48)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_import_rows');
        Schema::dropIfExists('organization_import_batches');

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropColumn(['restrictions', 'access_points']);
        });
    }
};
