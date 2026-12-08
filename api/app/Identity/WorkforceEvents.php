<?php

namespace App\Identity;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class WorkforceEvents
{
    public function __construct(private WorkforceAccess $access) {}

    public const OFFBOARDED = 'employee.offboarded';

    public const SCOPE_CHANGED = 'employee.scope_changed';

    // Writers hold the organization's lock until commit, preserving its event order.
    public function append(stdClass $actor, stdClass $previous, ?array $next, string $type, int $version): void
    {
        DB::table('workforce_events')->insert([
            'event_key' => (string) Str::ulid(),
            'organization_id' => $previous->organization_id,
            'employee_id' => $previous->id,
            'previous_branch_id' => $previous->branch_id,
            'previous_team_id' => $previous->team_id,
            'next_branch_id' => $next['branch_id'] ?? null,
            'next_team_id' => $next['team_id'] ?? null,
            'type' => $type,
            'payload' => json_encode([
                'actor_employee_id' => $actor->id,
                'previous_role' => $previous->role,
                'next_role' => $next['role'] ?? null,
                'session_version' => $version,
                'extension' => $previous->extension,
                'active' => $next !== null,
            ], JSON_THROW_ON_ERROR),
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function visibleTo(stdClass $employee): Builder
    {
        return $this->access->workforceEvents($employee);
    }
}
