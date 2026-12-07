<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table): void {
            $table->string('id', 48)->primary();
            $table->string('name');
            $table->string('timezone', 64);
        });

        Schema::create('branches', function (Blueprint $table): void {
            $table->string('id', 48)->primary();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('name');
        });

        Schema::create('teams', function (Blueprint $table): void {
            $table->string('id', 48)->primary();
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->unique(['branch_id', 'id']);
            $table->string('name');
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->string('id', 48)->primary();
            $table->foreignId('user_id')->unique()->constrained();
            $table->string('organization_id', 48);
            $table->foreign('organization_id')->references('id')->on('organizations');
            $table->string('branch_id', 48)->nullable();
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('team_id', 48)->nullable();
            $table->foreign(['branch_id', 'team_id'])->references(['branch_id', 'id'])->on('teams');
            $table->string('role', 24);
            $table->string('extension', 16)->nullable()->unique();
            $table->boolean('active');
        });

        // Synthetic call-matching inputs only. The CRM phone index belongs to Tier 2.
        Schema::create('fixture_customers', function (Blueprint $table): void {
            $table->string('id', 48)->primary();
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->string('assigned_employee_id', 48);
            $table->foreign('assigned_employee_id')->references('id')->on('employees');
            $table->string('phone', 24)->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_customers');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('teams');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('organizations');
    }
};
