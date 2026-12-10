<?php

namespace App\Workflow;

use App\Identity\PrivilegedAudit;
use App\Jobs\BackfillLeadTasks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class TaskPolicy
{
    public function __construct(private PrivilegedAudit $audit) {}

    public function find(string $organizationId, ?string $branchId, string $kind): ?stdClass
    {
        return DB::table('workflow_task_policies')->where('organization_id', $organizationId)
            ->where('kind', $kind)->where('branch_id', $branchId)->first()
            ?? DB::table('workflow_task_policies')->where('organization_id', $organizationId)
                ->where('kind', $kind)->whereNull('branch_id')->first();
    }

    public function list(stdClass $actor): array
    {
        return DB::table('workflow_task_policies')->where('organization_id', $actor->organization_id)
            ->when($actor->branch_id !== null, fn ($q) => $q->where(fn ($scope) => $scope->where('branch_id', $actor->branch_id)->orWhereNull('branch_id')))
            ->orderBy('branch_id')->orderBy('kind')->get()->map(fn ($row) => (array) $row)->all();
    }

    public function save(stdClass $actor, array $input): array
    {
        $branch = $actor->role === 'super_admin' ? ($input['branch_id'] ?? null) : $actor->branch_id;
        if ($actor->role !== 'super_admin' && isset($input['branch_id']) && $input['branch_id'] !== $actor->branch_id) {
            abort(403);
        }
        if ($branch !== null) {
            abort_unless(DB::table('branches')->where('id', $branch)->where('organization_id', $actor->organization_id)->exists(), 422);
        }

        return DB::transaction(function () use ($actor, $branch, $input): array {
            DB::table('organizations')->where('id', $actor->organization_id)->lockForUpdate()->firstOrFail();
            $query = DB::table('workflow_task_policies')->where('organization_id', $actor->organization_id)
                ->where('scope_key', $branch ?? '*')->where('kind', $input['kind']);
            $existing = $query->first();
            $now = now('UTC');
            $values = [
                'due_after_minutes' => $input['due_after_minutes'],
                'sla_after_minutes' => $input['sla_after_minutes'],
                'reminder_before_minutes' => $input['reminder_before_minutes'] ?? null,
                'assignment_mode' => $input['assignment_mode'] ?? 'manual',
                'updated_at' => $now,
            ];
            if ($existing) {
                $query->update($values);
                $id = $existing->id;
            } else {
                $id = (string) Str::ulid();
                DB::table('workflow_task_policies')->insert($values + [
                    'id' => $id, 'organization_id' => $actor->organization_id, 'branch_id' => $branch,
                    'scope_key' => $branch ?? '*', 'kind' => $input['kind'], 'created_at' => $now,
                ]);
            }

            $this->audit->structure($actor, 'workflow_policy', $id, $branch,
                $existing ? 'updated' : 'created', $input['reason']);
            if (! $existing && $input['kind'] === 'lead_follow_up') {
                BackfillLeadTasks::dispatch($actor->organization_id, $branch)->afterCommit();
            }

            return (array) DB::table('workflow_task_policies')->where('id', $id)->first();
        }, 3);
    }
}
