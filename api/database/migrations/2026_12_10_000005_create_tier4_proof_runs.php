<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tier4_proof_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48)->index();
            $table->string('actor_employee_id', 48);
            $table->string('environment', 24);
            $table->string('status', 24);
            $table->json('checks');
            $table->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tier4_proof_runs');
    }
};
