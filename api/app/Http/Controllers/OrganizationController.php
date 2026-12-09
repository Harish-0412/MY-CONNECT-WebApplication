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

        return response()->json(['data' => [
            'organization' => DB::table('organizations')->where('id', $actor->organization_id)->first(['id', 'name', 'timezone', 'revision']),
            'branches' => $this->access->branches($actor)->orderBy('name')->orderBy('id')->get(['id', 'name', 'revision']),
            'departments' => $this->access->departments($actor)->orderBy('name')->orderBy('id')->get(['id', 'name', 'branch_id', 'revision']),
            'teams' => $this->access->teams($actor)->orderBy('name')->orderBy('id')->get(['id', 'name', 'branch_id', 'department_id', 'revision']),
        ]]);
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
            'branches' => ['id', 'name', 'revision'],
            'departments' => ['id', 'name', 'revision', 'branch_id'],
            'teams' => ['id', 'name', 'revision', 'branch_id', 'department_id'],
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

        return $rules;
    }

    private function values(string $kind, string $branch, array $input): array
    {
        $values = ['name' => $input['name']];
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
