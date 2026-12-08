<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table): void {
            $table->string('id', 48)->primary();
            $table->string('branch_id', 48);
            $table->foreign('branch_id')->references('id')->on('branches');
            $table->unique(['branch_id', 'id']);
            $table->string('name');
            $table->unsignedBigInteger('revision')->default(1);
        });
        foreach (['organizations', 'branches', 'teams'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->unsignedBigInteger('revision')->default(1));
        }
        Schema::table('teams', function (Blueprint $table): void {
            $table->string('department_id', 48)->nullable();
            $table->foreign(['branch_id', 'department_id'])->references(['branch_id', 'id'])->on('departments');
        });
        Schema::table('privileged_audit', function (Blueprint $table): void {
            $table->string('target_employee_id', 48)->nullable()->change();
            $table->string('structure_type', 24)->nullable();
            $table->string('structure_id', 48)->nullable();
        });
        // A prior rollback stores the target in the original identifier column.
        foreach (['organization', 'branches', 'departments', 'teams'] as $kind) {
            DB::table('privileged_audit')->where('action', 'like', $kind.'.%')->whereNull('structure_id')
                ->update(['structure_type' => $kind, 'structure_id' => DB::raw('target_employee_id'), 'target_employee_id' => null]);
        }
    }

    public function down(): void
    {
        // Retain the historical target identifier when reverting to the employee-only schema.
        DB::table('privileged_audit')->whereNull('target_employee_id')
            ->update(['target_employee_id' => DB::raw('structure_id')]);
        Schema::table('privileged_audit', function (Blueprint $table): void {
            $table->string('target_employee_id', 48)->nullable(false)->change();
            $table->dropColumn(['structure_type', 'structure_id']);
        });
        Schema::table('teams', fn (Blueprint $table) => $table->dropForeign(['branch_id', 'department_id']));
        Schema::table('teams', fn (Blueprint $table) => $table->dropColumn('department_id'));
        foreach (['organizations', 'branches', 'teams'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->dropColumn('revision'));
        }
        Schema::dropIfExists('departments');
    }
};
