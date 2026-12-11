<?php

namespace App\Crm;

use App\Identity\WorkforceAccess;
use App\Telephony\AvailabilityService;
use App\Workflow\TaskWorkflow;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class AssignmentEngine
{
    public function __construct(private WorkforceAccess $access, private TaskWorkflow $workflow) {}

    public function queue(stdClass $actor, array $input): LengthAwarePaginator
    {
        return $this->access->leads($actor)->whereNull('crm_leads.owner_id')
            ->when(isset($input['branch_id']), fn (Builder $query) => $query->where('crm_contacts.branch_id', $input['branch_id']))
            ->orderBy('crm_leads.created_at')->orderBy('crm_leads.id')
            ->paginate(50, ['crm_leads.id', 'crm_leads.title', 'crm_leads.created_at', 'crm_leads.version',
                'crm_contacts.id as contact_id', 'crm_contacts.name as contact_name',
                'crm_contacts.branch_id', 'branches.name as branch']);
    }

    public function owners(stdClass $actor, string $branch, ?string $team): array
    {
        abort_unless(in_array($branch, $this->access->branches($actor)->pluck('id')->all(), true), 404);
        $team = $this->assignmentTeam($actor, $branch, $team);

        return $this->eligible($branch, $team)->orderBy('users.name')->orderBy('employees.id')
            ->get(['employees.id', 'employees.team_id', 'users.name'])
            ->map(fn ($row) => ['id' => $row->id, 'name' => $row->name, 'team_id' => $row->team_id])->all();
    }

    public function autoOwner(string $branch): ?stdClass
    {
        $eligible = $this->eligible($branch, null)->orderBy('employees.id')
            ->get(['employees.id', 'employees.team_id', 'users.name']);
        if ($eligible->isEmpty()) {
            return null;
        }
        $scope = $branch.':*';
        $cursor = DB::table('crm_assignment_cursors')->where('scope', $scope)->lockForUpdate()->first();
        if (! $cursor) {
            DB::table('crm_assignment_cursors')->insert([
                'id' => (string) Str::ulid(), 'scope' => $scope, 'branch_id' => $branch,
                'team_id' => null, 'last_employee_id' => null,
            ]);
            $cursor = DB::table('crm_assignment_cursors')->where('scope', $scope)->lockForUpdate()->first();
        }
        $last = $eligible->search(fn ($row) => $row->id === $cursor->last_employee_id);
        $next = $eligible[($last === false ? 0 : $last + 1) % $eligible->count()];
        DB::table('crm_assignment_cursors')->where('scope', $scope)->update(['last_employee_id' => $next->id]);

        return $next;
    }

    // Move one or more leads to an employee or back to the branch queue.
    public function assign(stdClass $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input): array {
            $this->lock($actor);
            $prior = DB::table('crm_assignments')->where('actor_id', $actor->id)
                ->where('request_id', $input['request_id'])->exists();
            if ($prior) {
                return ['replayed' => true, 'assigned' => 0, 'leads' => []];
            }
            $leads = $this->leads($actor, $input['lead_ids'], $input['lead_versions'] ?? []);
            $employee = $input['employee_id'] ?? null;
            if ($actor->role === 'team_leader' && $employee === null) {
                throw ValidationException::withMessages(['employee_id' => 'Choose a member of your team.']);
            }
            $owner = null;
            if ($employee !== null) {
                $owner = $this->eligibility($actor, $employee, $leads->first()->branch_id);
                foreach ($leads as $lead) {
                    if ($lead->branch_id !== $owner->branch_id) {
                        throw ValidationException::withMessages([
                            'employee_id' => 'The selected employee belongs to another branch.',
                        ]);
                    }
                }
            }
            $rule = count($input['lead_ids']) > 1 ? 'bulk' : 'manual';
            foreach ($leads as $lead) {
                $this->move($actor, $lead, $owner, $input['request_id'], $rule, $input['note'] ?? null);
            }

            DB::afterCommit(fn () => app(AvailabilityService::class)->invalidateRoutingSnapshot($actor->organization_id));

            return ['replayed' => false, 'assigned' => $leads->count(), 'leads' => $leads->pluck('id')->all()];
        }, 3);
    }

    public function roundRobin(stdClass $actor, array $input): array
    {
        return DB::transaction(function () use ($actor, $input): array {
            $this->lock($actor);
            $prior = DB::table('crm_assignments')->where('actor_id', $actor->id)
                ->where('request_id', $input['request_id'])->exists();
            if ($prior) {
                return ['replayed' => true, 'assigned' => 0, 'distribution' => []];
            }
            $branch = $input['branch_id'];
            abort_unless(in_array($branch, $this->access->branches($actor)->pluck('id')->all(), true), 404);
            $team = $this->assignmentTeam($actor, $branch, $input['team_id'] ?? null);
            $eligible = $this->eligible($branch, $team)->orderBy('employees.id')
                ->get(['employees.id', 'employees.team_id', 'users.name'])->values();
            if ($eligible->isEmpty()) {
                throw ValidationException::withMessages([
                    'branch_id' => 'This branch has no eligible employees. Assign the work manually or add a team member.',
                ]);
            }
            $leads = $this->leads($actor, $input['lead_ids'], $input['lead_versions'] ?? []);
            foreach ($leads as $lead) {
                if ($lead->branch_id !== $branch) {
                    throw ValidationException::withMessages([
                        'lead_ids' => 'Every selected lead must belong to the chosen branch.',
                    ]);
                }
            }
            $scope = $branch.':'.($team ?? '*');
            $cursor = DB::table('crm_assignment_cursors')->where('scope', $scope)->lockForUpdate()->first();
            if ($cursor === null) {
                DB::table('crm_assignment_cursors')->insert(['id' => (string) Str::ulid(), 'scope' => $scope,
                    'branch_id' => $branch, 'team_id' => $team, 'last_employee_id' => null]);
                $cursor = DB::table('crm_assignment_cursors')->where('scope', $scope)->lockForUpdate()->first();
            }
            $start = $cursor->last_employee_id === null ? 0
                : $eligible->search(fn ($row) => $row->id === $cursor->last_employee_id);
            $start = $start === false ? 0 : ($start + 1) % $eligible->count();
            $distribution = [];
            foreach ($leads->values() as $offset => $lead) {
                $owner = $eligible[($start + $offset) % $eligible->count()];
                $this->move($actor, $lead, (object) ['id' => $owner->id, 'name' => $owner->name,
                    'team_id' => $owner->team_id, 'branch_id' => $branch], $input['request_id'], 'round_robin', null);
                $distribution[$owner->id] = ($distribution[$owner->id] ?? 0) + 1;
            }
            DB::table('crm_assignment_cursors')->where('scope', $scope)
                ->update(['last_employee_id' => $eligible[($start + $leads->count() - 1) % $eligible->count()]->id]);
            $organizationId = $actor->organization_id;
            DB::afterCommit(fn () => app(AvailabilityService::class)->invalidateRoutingSnapshot($organizationId));

            return ['replayed' => false, 'assigned' => $leads->count(),
                'distribution' => collect($distribution)->map(fn ($count, $id) => ['employee_id' => $id, 'count' => $count])->values()->all()];
        }, 3);
    }

    public function history(stdClass $actor, string $lead): array
    {
        $this->access->leads($actor)->where('crm_leads.id', $lead)->firstOrFail(['crm_leads.id']);

        return DB::table('crm_assignments')->leftJoin('employees as owners', 'owners.id', '=', 'crm_assignments.employee_id')
            ->leftJoin('users as owner', 'owner.id', '=', 'owners.user_id')
            ->where('crm_assignments.lead_id', $lead)->orderByDesc('crm_assignments.occurred_at')
            ->orderByDesc('crm_assignments.id')
            ->get(['crm_assignments.id', 'crm_assignments.rule', 'crm_assignments.employee_id',
                'crm_assignments.previous_employee_id', 'crm_assignments.note', 'crm_assignments.occurred_at',
                'owner.name as owner_name'])
            ->map(fn ($row) => ['id' => $row->id, 'rule' => $row->rule, 'employee_id' => $row->employee_id,
                'employee_name' => $row->owner_name, 'previous_employee_id' => $row->previous_employee_id,
                'note' => $row->note, 'occurred_at' => $row->occurred_at])->all();
    }

    // Called inside the offboarding transaction. Open work returns to the branch queue.
    public function release(stdClass $manager, stdClass $employee, string $reason): int
    {
        $leads = $this->access->leads($manager)->where('crm_leads.owner_id', $employee->id)
            ->lockForUpdate()->get(['crm_leads.id', 'crm_leads.title', 'crm_leads.version', 'crm_contacts.branch_id']);
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        foreach ($leads as $lead) {
            DB::table('crm_leads')->where('id', $lead->id)->update([
                'owner_id' => null, 'owner_name' => null, 'team_id' => null, 'version' => $lead->version + 1,
            ]);
            DB::table('crm_assignments')->insert(['id' => (string) Str::ulid(), 'lead_id' => $lead->id,
                'branch_id' => $lead->branch_id, 'team_id' => null, 'employee_id' => null,
                'previous_employee_id' => $employee->id, 'actor_id' => $manager->id, 'rule' => 'offboarding',
                'request_id' => (string) Str::uuid(), 'note' => mb_substr($reason, 0, 500), 'occurred_at' => $now]);
            DB::table('crm_lead_events')->insert(['id' => (string) Str::ulid(), 'lead_id' => $lead->id,
                'kind' => 'lead.assigned', 'actor_id' => $manager->id, 'actor_name' => $manager->name ?? 'Administrator',
                'occurred_at' => $now, 'note' => 'Returned to the branch queue after offboarding.']);
            $this->workflow->syncLead($manager->organization_id, $lead->branch_id, $lead->id, $lead->title, null, null);
        }

        return $leads->count();
    }

    private function move(stdClass $actor, object $lead, ?object $owner, string $request, string $rule, ?string $note): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('crm_leads')->where('id', $lead->id)->update([
            'owner_id' => $owner?->id, 'owner_name' => $owner?->name, 'team_id' => $owner?->team_id,
            'version' => $lead->version + 1,
        ]);
        DB::table('crm_assignments')->insert(['id' => (string) Str::ulid(), 'lead_id' => $lead->id,
            'branch_id' => $lead->branch_id, 'team_id' => $owner?->team_id, 'employee_id' => $owner?->id,
            'previous_employee_id' => $lead->owner_id ?? null, 'actor_id' => $actor->id, 'rule' => $rule,
            'request_id' => $request, 'note' => $note === null ? null : mb_substr($note, 0, 500), 'occurred_at' => $now]);
        DB::table('crm_lead_events')->insert(['id' => (string) Str::ulid(), 'lead_id' => $lead->id,
            'kind' => 'lead.assigned', 'actor_id' => $actor->id, 'actor_name' => $actor->name ?? 'Administrator',
            'occurred_at' => $now, 'note' => $owner === null
                ? 'Returned to the branch queue.'
                : 'Assigned to '.$owner->name.($note === null ? '.' : '. '.$note)]);
        $this->workflow->syncLead($actor->organization_id, $lead->branch_id, $lead->id, $lead->title, $owner?->id, $owner?->team_id);
    }

    private function leads(stdClass $actor, array $ids, array $versions)
    {
        $ids = array_values(array_unique($ids));
        $rows = $this->access->leads($actor)->whereIn('crm_leads.id', $ids)->lockForUpdate()
            ->get(['crm_leads.id', 'crm_leads.title', 'crm_leads.version', 'crm_leads.owner_id', 'crm_leads.owner_name',
                'crm_leads.team_id', 'crm_contacts.branch_id']);
        $missing = array_diff($ids, $rows->pluck('id')->all());
        abort_if($missing !== [], 404);
        foreach ($rows as $row) {
            if (isset($versions[$row->id]) && (int) $versions[$row->id] !== (int) $row->version) {
                throw ValidationException::withMessages([
                    'lead_versions' => 'Someone changed this lead. Reload the queue before you assign it.',
                ]);
            }
        }

        return $rows;
    }

    private function eligibility(stdClass $actor, string $employee, ?string $branch = null): object
    {
        $row = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.id', $employee)->where('employees.active', true)
            ->whereNotNull('users.email_verified_at')->whereIn('employees.role', ['employee', 'team_leader'])
            ->whereIn('employees.branch_id', $this->access->branches($actor)->pluck('id'))
            ->when($branch !== null, fn (Builder $query) => $query->where('employees.branch_id', $branch))
            ->when($actor->role === 'team_leader', fn (Builder $query) => $query->where('employees.team_id', $actor->team_id))
            ->first(['employees.id', 'employees.team_id', 'employees.branch_id', 'users.name']);
        if ($row === null) {
            throw ValidationException::withMessages([
                'employee_id' => 'Choose an active employee in your scope who can take work.',
            ]);
        }

        return $row;
    }

    private function assignmentTeam(stdClass $actor, string $branch, ?string $team): ?string
    {
        if ($actor->role === 'team_leader') {
            abort_unless($actor->team_id !== null && $this->access->teams($actor)
                ->where('teams.id', $actor->team_id)->where('teams.branch_id', $branch)->exists(), 403);
            if ($team !== null && $team !== $actor->team_id) {
                throw ValidationException::withMessages(['team_id' => 'Choose your own team.']);
            }

            return $actor->team_id;
        }
        if ($team !== null && ! $this->access->teams($actor)->where('teams.id', $team)
            ->where('teams.branch_id', $branch)->exists()) {
            throw ValidationException::withMessages(['team_id' => 'Choose a team in the selected branch.']);
        }

        return $team;
    }

    private function eligible(string $branch, ?string $team): Builder
    {
        return DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.branch_id', $branch)->where('employees.active', true)
            ->whereNotNull('users.email_verified_at')->whereIn('employees.role', ['employee', 'team_leader'])
            ->when($team !== null, fn (Builder $query) => $query->where('employees.team_id', $team));
    }

    private function lock(stdClass $actor): void
    {
        DB::table('organizations')->where('id', $actor->organization_id)->lockForUpdate()->first();
    }
}
