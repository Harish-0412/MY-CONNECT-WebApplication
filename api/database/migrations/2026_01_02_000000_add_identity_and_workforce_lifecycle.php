<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('session_version')->default(1);
            $table->text('mfa_secret')->nullable();
            $table->timestamp('mfa_confirmed_at')->nullable();
            $table->unsignedBigInteger('mfa_last_step')->nullable();
            $table->text('mfa_recovery_codes')->nullable();
        });
        Schema::table('employees', function (Blueprint $table): void {
            $table->text('endpoint')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
        });
        Schema::create('employee_invitations', function (Blueprint $table): void {
            $table->string('employee_id', 48)->primary();
            $table->foreign('employee_id')->references('id')->on('employees');
            $table->char('token_digest', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
        });
        Schema::create('employee_memberships', function (Blueprint $table): void {
            $table->id();
            $table->string('employee_id', 48);
            $table->foreign('employee_id')->references('id')->on('employees');
            $table->string('branch_id', 48)->nullable();
            $table->string('team_id', 48)->nullable();
            $table->string('role', 24);
            $table->dateTime('started_at', 6);
            $table->dateTime('ended_at', 6)->nullable();
            $table->index(['employee_id', 'ended_at']);
        });
        Schema::create('extension_reservations', function (Blueprint $table): void {
            $table->string('extension', 16)->primary();
            $table->string('employee_id', 48);
            $table->foreign('employee_id')->references('id')->on('employees');
            $table->timestamp('assigned_at');
            $table->timestamp('retired_at')->nullable();
        });
        Schema::create('extension_allocator', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('next_extension')->nullable();
        });
        DB::table('extension_allocator')->insert(['id' => 1]);

        $migratedAt = now('UTC');
        DB::table('employees')->orderBy('id')->chunkById(200, function ($employees) use ($migratedAt): void {
            foreach ($employees as $employee) {
                if ($employee->extension !== null) {
                    DB::table('extension_reservations')->insert([
                        'extension' => $employee->extension,
                        'employee_id' => $employee->id,
                        'assigned_at' => $migratedAt,
                        'retired_at' => $employee->active ? null : $migratedAt,
                    ]);
                }
                if ($employee->active) {
                    DB::table('employee_memberships')->insert([
                        'employee_id' => $employee->id,
                        'branch_id' => $employee->branch_id,
                        'team_id' => $employee->team_id,
                        'role' => $employee->role,
                        'started_at' => $migratedAt,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extension_allocator');
        Schema::dropIfExists('extension_reservations');
        Schema::dropIfExists('employee_memberships');
        Schema::dropIfExists('employee_invitations');
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn(['endpoint', 'revision']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn([
            'session_version', 'mfa_secret', 'mfa_confirmed_at', 'mfa_last_step', 'mfa_recovery_codes',
        ]));
    }
};
