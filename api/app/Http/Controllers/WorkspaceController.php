<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

class WorkspaceController
{
    public function me(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        return response()->json(['data' => [
            'employee_id' => $employee->id,
            'name' => $request->user()->name,
            'role' => $employee->role,
            'scope' => [
                'organization_id' => $employee->organization_id,
                'organization_name' => $employee->organization_name,
                'branch_id' => $employee->branch_id,
                'branch_name' => $employee->branch_name,
                'team_id' => $employee->team_id,
                'team_name' => $employee->team_name,
            ],
            'permissions' => ['workspace.read', 'directory.read'],
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);

        $staff = DB::table('employees')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('branches', 'branches.id', '=', 'employees.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'employees.team_id')
            ->where('employees.organization_id', $employee->organization_id);

        match ($employee->role) {
            'super_admin' => null,
            'branch_admin' => $staff->where('employees.branch_id', $employee->branch_id),
            'team_leader' => $staff->where('employees.branch_id', $employee->branch_id)
                ->where('employees.team_id', $employee->team_id),
            'employee' => $staff->where('employees.id', $employee->id),
        };

        $page = $staff->orderBy('users.name')->orderBy('employees.id')->paginate(25, [
            'employees.id as employee_id', 'users.name', 'employees.role', 'branches.name as branch',
            'teams.name as team', 'employees.extension', 'employees.active',
        ], page: $input['page'] ?? 1);

        return response()->json([
            'data' => $page->getCollection()->map(fn (stdClass $member) => [
                'employee_id' => $member->employee_id,
                'name' => $member->name,
                'role' => $member->role,
                'branch' => $member->branch,
                'team' => $member->team,
                'extension' => $member->extension,
                'active' => (bool) $member->active,
            ])->all(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function currentEmployee(Request $request): stdClass
    {
        $employee = DB::table('employees')
            ->join('organizations', 'organizations.id', '=', 'employees.organization_id')
            ->leftJoin('branches', 'branches.id', '=', 'employees.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'employees.team_id')
            ->where('employees.user_id', $request->user()->id)
            ->first([
                'employees.*', 'organizations.name as organization_name',
                'branches.name as branch_name', 'teams.name as team_name',
            ]);
        abort_unless($employee?->active, 403);

        $validScope = match ($employee->role) {
            'super_admin', 'employee' => true,
            'branch_admin' => $employee->branch_id !== null,
            'team_leader' => $employee->branch_id !== null && $employee->team_id !== null,
            default => false,
        };
        abort_unless($validScope, 403);

        return $employee;
    }
}
