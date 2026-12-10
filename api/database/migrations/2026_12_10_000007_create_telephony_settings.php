<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telephony_settings', function (Blueprint $table): void {
            $table->string('organization_id', 48)->primary();
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->string('provider', 32)->default('fake');
            $table->string('incoming_number', 32)->nullable();
            $table->string('outgoing_number', 32)->nullable();
            $table->string('exotel_subdomain', 120)->nullable();
            $table->string('exotel_account_sid', 120)->nullable();
            $table->text('exotel_api_key_encrypted')->nullable();
            $table->text('exotel_api_token_encrypted')->nullable();
            $table->text('webhook_secret_encrypted')->nullable();
            $table->boolean('allow_manual_dial')->default(true);
            $table->unsignedInteger('account_max_concurrency')->default(10);
            $table->unsignedInteger('reserved_inbound_headroom')->default(2);
            $table->unsignedInteger('branch_max_concurrency')->default(5);
            $table->unsignedInteger('employee_per_minute')->default(5);
            $table->unsignedInteger('employee_daily_calls')->default(150);
            $table->unsignedInteger('customer_daily_calls')->default(3);
            $table->unsignedInteger('organization_daily_calls')->default(5000);
            $table->boolean('enforce_contact_windows')->default(false);
            $table->unsignedTinyInteger('contact_window_start')->default(9);
            $table->unsignedTinyInteger('contact_window_end')->default(21);
            $table->string('updated_by_employee_id', 48)->nullable();
            $table->foreign('updated_by_employee_id')->references('id')->on('employees')->nullOnDelete();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telephony_settings');
    }
};
