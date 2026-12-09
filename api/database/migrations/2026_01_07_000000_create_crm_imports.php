<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_imports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->uuid('request_id');
            $table->unique(['branch_id', 'request_id']);
            $table->char('file_hash', 64);
            $table->string('format', 4);
            $table->json('mapping');
            $table->string('status', 16);
            $table->unsignedInteger('revision')->default(1);
            $table->char('catalog_version', 64)->nullable();
            $table->string('error', 255)->nullable();
            $table->json('result')->nullable();
            $table->dateTime('expires_at')->index();
            $table->boolean('purged')->default(false);
        });
        Schema::create('crm_import_rows', function (Blueprint $table): void {
            $table->foreignUlid('import_id')->constrained('crm_imports');
            $table->unsignedInteger('number');
            $table->primary(['import_id', 'number']);
            $table->text('preview')->nullable();
            $table->mediumText('payload')->nullable();
        });
        Schema::create('crm_import_references', function (Blueprint $table): void {
            $table->string('branch_id', 48);
            $table->char('reference_key', 64);
            $table->primary(['branch_id', 'reference_key']);
            $table->char('fingerprint', 64);
            $table->foreignUlid('lead_id')->constrained('crm_leads');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_import_references');
        Schema::dropIfExists('crm_import_rows');
        Schema::dropIfExists('crm_imports');
    }
};
