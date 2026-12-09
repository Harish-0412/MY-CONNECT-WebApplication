<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class PrivilegedAudit
{
    public function structure(stdClass $actor, string $kind, string $id, ?string $branch, string $action, string $reason): void
    {
        DB::table('privileged_audit')->insert([
            'entry_key' => (string) Str::ulid(), 'organization_id' => $actor->organization_id,
            'branch_id' => $branch, 'team_id' => $kind === 'teams' ? $id : null,
            'actor_employee_id' => $actor->id, 'actor_role' => $actor->role,
            'structure_type' => $kind, 'structure_id' => $id,
            'action' => $kind.'.'.$action, 'reason' => $reason,
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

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
