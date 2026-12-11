<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['mfa_secret', 'mfa_confirmed_at', 'mfa_last_step', 'mfa_recovery_codes'];

    public function up(): void
    {
        $present = array_values(array_filter(self::COLUMNS, fn (string $column): bool => Schema::hasColumn('users', $column)));
        if ($present !== []) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn($present));
        }
    }

    public function down(): void
    {
        // The second factor was removed; these columns are not restored.
    }
};
