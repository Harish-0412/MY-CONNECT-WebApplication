<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_task_policies', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->string('branch_id', 48)->nullable();
            $table->string('scope_key', 48);
            $table->string('kind', 32);
            $table->unsignedInteger('due_after_minutes');
            $table->unsignedInteger('sla_after_minutes');
            $table->unsignedInteger('reminder_before_minutes')->nullable();
            $table->string('assignment_mode', 24)->default('manual');
            $table->timestamps();
            $table->unique(['organization_id', 'scope_key', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_task_policies');
    }
};
