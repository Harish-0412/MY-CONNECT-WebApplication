<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->ulid('notification_key')->unique();
            $table->string('organization_id');
            $table->string('branch_id')->nullable();
            $table->string('recipient_employee_id');
            $table->string('category');
            $table->string('title');
            $table->text('body');
            $table->string('action_url')->nullable();
            $table->json('metadata')->nullable();
            $table->enum('status', ['pending', 'delivered', 'read', 'acknowledged', 'failed', 'escalated', 'cancelled'])->default('pending');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->integer('retry_attempts')->default(0);
            $table->integer('max_retries')->default(3);
            $table->timestamp('next_retry_at')->nullable();
            $table->string('related_type')->nullable();
            $table->string('related_id')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'recipient_employee_id', 'status']);
            $table->index(['expires_at']);
            $table->index(['next_retry_at']);
        });

        Schema::create('reminder_schedules', function (Blueprint $table): void {
            $table->id();
            $table->ulid('schedule_key')->unique();
            $table->string('organization_id');
            $table->string('branch_id')->nullable();
            $table->string('title');
            $table->enum('schedule_type', ['one_time', 'daily', 'weekly', 'monthly', 'cron']);
            $table->string('cron_expression')->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->json('recurrence_rules')->nullable();
            $table->string('notification_category');
            $table->json('notification_template')->nullable();
            $table->enum('status', ['active', 'paused', 'completed', 'cancelled'])->default('active');
            $table->json('retry_policy')->nullable();
            $table->json('escalation_rules')->nullable();
            $table->string('created_by_employee_id');
            $table->timestamps();

            $table->index(['organization_id', 'status']);
            $table->index(['starts_at']);
        });

        Schema::create('delivery_logs', function (Blueprint $table): void {
            $table->id();
            $table->ulid('delivery_key')->unique();
            $table->string('notification_id');
            $table->string('organization_id');
            $table->string('channel');
            $table->enum('status', ['pending', 'sent', 'delivered', 'failed', 'bounced']);
            $table->text('error_message')->nullable();
            $table->json('provider_response')->nullable();
            $table->integer('attempt_number')->default(1);
            $table->timestamp('attempted_at');
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();

            $table->index(['notification_id']);
            $table->foreign('notification_id')->references('notification_key')->on('notifications')->cascadeOnUpdate();
        });

        Schema::create('escalation_events', function (Blueprint $table): void {
            $table->id();
            $table->ulid('escalation_key')->unique();
            $table->string('organization_id');
            $table->string('notification_id');
            $table->string('trigger_type');
            $table->string('from_employee_id');
            $table->string('to_employee_id');
            $table->string('escalation_level');
            $table->text('reason');
            $table->json('context')->nullable();
            $table->timestamp('escalated_at');
            $table->timestamps();

            $table->index(['organization_id']);
            $table->index(['notification_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('escalation_events');
        Schema::dropIfExists('delivery_logs');
        Schema::dropIfExists('reminder_schedules');
        Schema::dropIfExists('notifications');
    }
};
