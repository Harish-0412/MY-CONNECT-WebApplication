<?php

namespace App\Telephony;

use Illuminate\Support\Facades\DB;

final class FakeProvider
{
    public function route(string $phone, ?string $selectedBranch = null, bool $appAvailable = true): array
    {
        if (! $appAvailable) {
            return ['route' => 'provider_voicemail'];
        }

        $matches = DB::table('fixture_customers')->where('phone', $phone)->orderBy('branch_id')->get();
        $branchIds = $matches->pluck('branch_id')->unique()->values()->all();
        if ($branchIds === []) {
            return ['route' => 'general_intake'];
        }
        if ($selectedBranch !== null && ! in_array($selectedBranch, $branchIds, true)) {
            return ['route' => 'general_intake'];
        }
        if (count($branchIds) > 1 && $selectedBranch === null) {
            return ['route' => 'branch_selection', 'branch_ids' => $branchIds];
        }

        $match = $matches->firstWhere('branch_id', $selectedBranch ?? $branchIds[0]);
        $employee = DB::table('employees')->where('id', $match->assigned_employee_id)
            ->where('branch_id', $match->branch_id)->where('active', true)->whereNotNull('extension')->first();
        if ($employee === null) {
            return ['route' => 'branch_queue', 'branch_id' => $match->branch_id];
        }

        return ['route' => 'employee', 'employee_id' => $employee->id, 'extension' => $employee->extension];
    }

    public function events(): array
    {
        return json_decode(file_get_contents(base_path('../fixtures/fake-events.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
