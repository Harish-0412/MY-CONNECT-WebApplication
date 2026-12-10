<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->string('sender_employee_id', 48)->nullable()->after('recipient_employee_id');
            $table->string('thread_key', 64)->nullable()->after('sender_employee_id');

            $table->index(['organization_id', 'sender_employee_id', 'created_at'], 'notifications_org_sender_created_idx');
            $table->index(['organization_id', 'thread_key', 'created_at'], 'notifications_org_thread_created_idx');
        });

        Schema::create('fcm_device_tokens', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('organization_id', 48);
            $table->string('employee_id', 48);
            $table->char('token_hash', 64);
            $table->text('token_encrypted');
            $table->string('platform', 24)->default('web');
            $table->string('device_label', 120)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'employee_id', 'token_hash'], 'fcm_tokens_emp_hash_unique');
            $table->index(['organization_id', 'employee_id', 'revoked_at'], 'fcm_tokens_active_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fcm_device_tokens');

        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('notifications_org_sender_created_idx');
            $table->dropIndex('notifications_org_thread_created_idx');
            $table->dropColumn(['sender_employee_id', 'thread_key']);
        });
    }
};
