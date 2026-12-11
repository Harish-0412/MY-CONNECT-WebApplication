<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_event_inbox', function (Blueprint $table): void {
            $table->string('organization_id', 48)->nullable()->after('id');
            $table->index(['organization_id', 'received_at'], 'provider_inbox_organization_received_index');
        });
    }

    public function down(): void
    {
        Schema::table('provider_event_inbox', function (Blueprint $table): void {
            $table->dropIndex('provider_inbox_organization_received_index');
            $table->dropColumn('organization_id');
        });
    }
};
