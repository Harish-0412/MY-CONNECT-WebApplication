<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->boolean('manual_dial_enabled')->default(false));
        DB::table('employees')->whereNotNull('access_points')->orderBy('id')->chunk(100, function ($employees): void {
            foreach ($employees as $employee) {
                $points = json_decode((string) $employee->access_points, true);
                if (is_array($points) && in_array('telephony.manual_dial', $points, true)) {
                    DB::table('employees')->where('id', $employee->id)->update(['manual_dial_enabled' => true]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('manual_dial_enabled'));
    }
};
