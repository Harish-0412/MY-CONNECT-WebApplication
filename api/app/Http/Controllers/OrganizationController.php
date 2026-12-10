<?php

namespace App\Http\Controllers;

use App\Identity\PrivilegedAudit;
use App\Identity\StructureInUse;
use App\Identity\WorkforceAccess;
use App\Rules\BusinessTimezone;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class OrganizationController
{
    public function __construct(private WorkforceAccess $access, private PrivilegedAudit $audit) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request->attributes->get('workforce.employee'), 'structure.read');

        $active = DB::table('employees')->where('organization_id', $actor->organization_id)->where('active', true);
        $branchMembers = $this->countBy((clone $active), 'branch_id');
        $teamMembers = $this->countBy((clone $active), 'team_id');
        $branchTeams = $this->countBy(DB::table('teams'), 'branch_id');
        $branchDepartments = $this->countBy(DB::table('departments'), 'branch_id');
        $departmentTeams = $this->countBy(DB::table('teams'), 'department_id');
        $departmentMembers = $this->countBy(DB::table('employees')->where('active', true)
            ->join('teams', 'teams.id', '=', 'employees.team_id'), 'teams.department_id');

        $rows = fn (Builder $query, string $kind, \Closure $counts) => $query->orderBy('name')->orderBy('id')
            ->get($this->columns($kind))->map(fn (stdClass $row) => array_merge((array) $row, $counts($row)));

        return response()->json(['data' => [
            'organization' => DB::table('organizations')->where('id', $actor->organization_id)->first(['id', 'name', 'timezone', 'revision']),
            'branches' => $rows($this->access->branches($actor), 'branches', fn (stdClass $row) => [
                'member_count' => $branchMembers[$row->id] ?? 0,
                'department_count' => $branchDepartments[$row->id] ?? 0,
                'team_count' => $branchTeams[$row->id] ?? 0,
            ]),
            'departments' => $rows($this->access->departments($actor), 'departments', fn (stdClass $row) => [
                'member_count' => $departmentMembers[$row->id] ?? 0,
                'team_count' => $departmentTeams[$row->id] ?? 0,
            ]),
            'teams' => $rows($this->access->teams($actor), 'teams', fn (stdClass $row) => [
                'member_count' => $teamMembers[$row->id] ?? 0,
            ]),
        ]]);
    }

    private function countBy(Builder $query, string $column): array
    {
        return $query->selectRaw($column.' as key, count(*) as aggregate')->whereNotNull($column)->groupBy($column)
            ->pluck('aggregate', 'key')->map(fn ($count) => (int) $count)->all();
    }

    public function settings(Request $request): Response
    {
        DB::transaction(function () use ($request): void {
            $actor = $this->access->authorize($this->access->lockActor($request->user()), 'organization.manage');
            $input = $request->validate($this->editRules() + ['timezone' => ['required', new BusinessTimezone]]);
            $query = DB::table('organizations')->where('id', $actor->organization_id);
            $this->checkRevision($query->first(), $input);
            $query->update(['name' => $input['name'], 'timezone' => $input['timezone'], 'revision' => $input['revision'] + 1]);
            $this->audit->structure($actor, 'organization', $actor->organization_id, null, 'updated', $input['reason']);
        }, 3);

        return response()->noContent();
    }

    public function show(Request $request, string $kind, string $id): JsonResponse
    {
        $actor = $this->access->authorize($request->attributes->get('workforce.employee'), 'structure.read');
        $row = $this->scoped($actor, $kind)->where('id', $id)->firstOrFail($this->columns($kind));

        return response()->json(['data' => $row]);
    }

    public function create(Request $request, string $kind): JsonResponse
    {
        $id = DB::transaction(function () use ($request, $kind): string {
            $actor = $this->writer($request, $kind);
            $input = $request->validate($this->rules($kind, true));
            $id = (string) Str::ulid();
            $parent = ['organization_id' => $actor->organization_id];
            $branch = $id;
            if ($kind !== 'branches') {
                $branch = $this->access->branches($actor)->where('id', $input['branch_id'])->firstOrFail()->id;
                $parent = ['branch_id' => $branch];
            }
            $values = $this->values($kind, $branch, $input);
            $this->uniqueName($kind, $parent, $values['name']);
            DB::table($kind)->insert(['id' => $id] + $parent + $values);
            $this->audit->structure($actor, $kind, $id, $branch, 'created', $input['reason']);

            return $id;
        }, 3);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function update(Request $request, string $kind, string $id): Response
    {
        DB::transaction(function () use ($request, $kind, $id): void {
            $actor = $this->writer($request, $kind);
            $query = $this->scoped($actor, $kind)->where('id', $id);
            $row = $query->firstOrFail();
            $input = $request->validate($this->rules($kind, false));
            $this->checkRevision($row, $input);
            $branch = $row->branch_id ?? $id;
            $parent = $kind === 'branches' ? ['organization_id' => $actor->organization_id] : ['branch_id' => $branch];
            $values = $this->values($kind, $branch, $input);
            $this->uniqueName($kind, $parent, $values['name'], $id);
            $query->update($values + ['revision' => $row->revision + 1]);
            $this->audit->structure($actor, $kind, $id, $branch, 'updated', $input['reason']);
        }, 3);

        return response()->noContent();
    }

    public function remove(Request $request, string $kind, string $id): Response
    {
        DB::transaction(function () use ($request, $kind, $id): void {
            $actor = $this->writer($request, $kind);
            $query = $this->scoped($actor, $kind)->where('id', $id);
            $row = $query->firstOrFail();
            $input = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:500']]);
            $this->checkRevision($row, $input);
            $references = match ($kind) {
                'branches' => ['branch_id', ['teams', 'departments', 'employees', 'employee_memberships', 'fixture_customers', 'crm_contacts', 'crm_catalog']],
                'departments' => ['department_id', ['teams']],
                'teams' => ['team_id', ['employees', 'employee_memberships', 'crm_leads']],
            };
            foreach ($references[1] as $table) {
                if (DB::table($table)->where($references[0], $id)->exists()) {
                    throw new StructureInUse('This item still has linked records or membership history.');
                }
            }
            $query->delete();
            $this->audit->structure($actor, $kind, $id, $row->branch_id ?? $id, 'deleted', $input['reason']);
        }, 3);

        return response()->noContent();
    }

    private function writer(Request $request, string $kind): stdClass
    {
        return $this->access->authorize($this->access->lockActor($request->user()),
            $kind === 'branches' ? 'branches.manage' : 'teams.manage');
    }

    private function scoped(stdClass $actor, string $kind): Builder
    {
        return match ($kind) {
            'branches' => $this->access->branches($actor),
            'departments' => $this->access->departments($actor),
            'teams' => $this->access->teams($actor),
        };
    }

    private function columns(string $kind): array
    {
        return match ($kind) {
            'branches' => ['id', 'name', 'description', 'location', 'leader_email', 'member_capacity', 'revision'],
            'departments' => ['id', 'name', 'description', 'leader_email', 'branch_id', 'revision'],
            'teams' => ['id', 'name', 'description', 'leader_email', 'member_capacity', 'branch_id', 'department_id', 'revision'],
        };
    }

    private function editRules(): array
    {
        return ['name' => ['required', 'string', 'max:150'], 'reason' => ['required', 'string', 'max:500'],
            'revision' => ['required', 'integer', 'min:1']];
    }

    private function rules(string $kind, bool $create): array
    {
        $rules = $this->editRules();
        if ($create) {
            unset($rules['revision']);
        }
        $rules['branch_id'] = $create && $kind !== 'branches' ? ['required', 'string', 'max:48'] : ['prohibited'];
        $rules['department_id'] = $kind === 'teams' ? ['nullable', 'string', 'max:48'] : ['prohibited'];
        $rules['description'] = ['nullable', 'string', 'max:500'];
        $rules['leader_email'] = ['nullable', 'email', 'max:254'];
        if ($kind === 'branches') {
            $rules['location'] = ['nullable', 'string', 'max:150'];
        }
        if ($kind !== 'departments') {
            $rules['member_capacity'] = ['nullable', 'integer', 'min:0', 'max:10000'];
        }

        return $rules;
    }

    private function values(string $kind, string $branch, array $input): array
    {
        $values = ['name' => $input['name']];
        foreach (['description', 'leader_email', 'location', 'member_capacity'] as $field) {
            if (array_key_exists($field, $input)) {
                $values[$field] = $input[$field] === '' ? null : $input[$field];
            }
        }
        if ($kind === 'teams' && array_key_exists('department_id', $input)) {
            $department = $input['department_id'];
            if ($department !== null && ! DB::table('departments')->where('branch_id', $branch)->where('id', $department)->exists()) {
                throw ValidationException::withMessages(['department_id' => 'Choose a department in the selected branch.']);
            }
            $values['department_id'] = $department;
        }

        return $values;
    }

    private function uniqueName(string $kind, array $parent, string $name, ?string $except = null): void
    {
        if (DB::table($kind)->where($parent)->where('name', $name)
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))->exists()) {
            throw ValidationException::withMessages(['name' => 'This name is already in use here.']);
        }
    }

    private function checkRevision(stdClass $row, array $input): void
    {
        abort_unless((int) $row->revision === (int) $input['revision'], 409);
    }
}
