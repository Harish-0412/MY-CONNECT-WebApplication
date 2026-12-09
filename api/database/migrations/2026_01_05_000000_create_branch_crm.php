<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_phone_index', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->unsignedInteger('key_version');
            $table->char('digest', 64);
            $table->unique(['organization_id', 'key_version', 'digest']);
        });
        Schema::create('crm_contacts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->foreignUlid('phone_index_id')->constrained('crm_phone_index');
            $table->text('encrypted_phone');
            $table->string('name', 150);
            $table->index(['branch_id', 'name']);
        });
        Schema::create('crm_leads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('contact_id')->constrained('crm_contacts');
            $table->string('team_id', 48)->nullable();
            $table->foreign('team_id')->references('id')->on('teams');
            $table->string('owner_id', 48)->nullable();
            $table->string('owner_name', 150)->nullable();
            $table->foreign('owner_id')->references('id')->on('employees');
            $table->string('created_by', 48);
            $table->uuid('request_id');
            $table->unique(['created_by', 'request_id']);
            $table->string('title', 180);
            $table->dateTime('created_at', 6);
        });
        Schema::create('crm_lead_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('lead_id')->constrained('crm_leads');
            $table->string('actor_id', 48);
            $table->uuid('request_id')->nullable();
            $table->unique(['actor_id', 'request_id']);
            $table->string('actor_name', 150);
            $table->string('kind', 32);
            $table->text('note')->nullable();
            $table->dateTime('occurred_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_lead_events');
        Schema::dropIfExists('crm_leads');
        Schema::dropIfExists('crm_contacts');
        Schema::dropIfExists('crm_phone_index');
    }
};
