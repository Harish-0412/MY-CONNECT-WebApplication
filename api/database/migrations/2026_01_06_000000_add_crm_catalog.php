<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_catalog', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('kind', 24);
            $table->string('label', 120);
            $table->boolean('archived')->default(false);
            $table->unsignedInteger('revision')->default(1);
            $table->json('options');
            $table->index(['organization_id', 'branch_id', 'kind']);
        });
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->unsignedInteger('catalog_revision')->default(1);
            $table->json('attribution')->nullable();
            $table->char('intake_catalog_hash', 64)->nullable();
        });
        Schema::table('crm_lead_events', fn (Blueprint $table) => $table->json('attribution')->nullable());
    }

    public function down(): void
    {
        Schema::table('crm_lead_events', fn (Blueprint $table) => $table->dropColumn('attribution'));
        Schema::table('crm_leads', fn (Blueprint $table) => $table->dropColumn(['catalog_revision', 'attribution', 'intake_catalog_hash']));
        Schema::dropIfExists('crm_catalog');
    }
};
