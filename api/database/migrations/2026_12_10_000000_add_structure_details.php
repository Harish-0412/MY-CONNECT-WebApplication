<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('description', 500)->nullable();
            $table->string('location', 150)->nullable();
            $table->string('leader_email', 254)->nullable();
            $table->unsignedSmallInteger('member_capacity')->nullable();
        });
        foreach (['departments', 'teams'] as $table) {
            Schema::table($table, function (Blueprint $schema): void {
                $schema->string('description', 500)->nullable();
                $schema->string('leader_email', 254)->nullable();
            });
        }
        Schema::table('teams', fn (Blueprint $table) => $table->unsignedSmallInteger('member_capacity')->nullable());
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['description', 'location', 'leader_email', 'member_capacity']));
        foreach (['departments', 'teams'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->dropColumn(['description', 'leader_email']));
        }
        Schema::table('teams', fn (Blueprint $table) => $table->dropColumn('member_capacity'));
    }
};
