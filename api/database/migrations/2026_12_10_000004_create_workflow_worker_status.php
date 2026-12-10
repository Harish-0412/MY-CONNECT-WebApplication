<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_worker_status', function (Blueprint $table): void {
            $table->string('job')->primary();
            $table->timestamp('last_started_at', 6)->nullable();
            $table->timestamp('last_completed_at', 6)->nullable();
            $table->timestamp('last_failed_at', 6)->nullable();
            $table->unsignedInteger('failure_count')->default(0);
            $table->string('last_error_type')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_worker_status');
    }
};
