<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class PrivilegedAudit
{
    public function record(?stdClass $actor, stdClass $target, string $action, string $reason): void
    {
        DB::table('privileged_audit')->insert([
            'entry_key' => (string) Str::ulid(),
            'organization_id' => $target->organization_id,
            'branch_id' => $target->branch_id,
            'team_id' => $target->team_id,
            'actor_employee_id' => $actor?->id,
            'actor_role' => $actor?->role,
            'target_employee_id' => $target->id,
            'action' => $action,
            'reason' => $reason,
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }
}
