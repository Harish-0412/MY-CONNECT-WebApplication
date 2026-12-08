<?php

namespace App\Http\Controllers;

use App\Identity\BrowserIdentity;
use App\Identity\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

class WorkspaceController
{
    public function __construct(private WorkforceAccess $access, private BrowserIdentity $identity) {}

    public function me(Request $request): JsonResponse
    {
        $employee = $request->attributes->get('workforce.employee');
        $enrollment = $request->attributes->get('identity.mfa_enrollment_required');
        $permissions = $enrollment ? [] : ['workspace.read', 'directory.read'];
        if (! $enrollment && ! $this->identity->demo($request) && $this->access->manageableRoles($employee) !== []) {
            $permissions[] = 'workforce.manage';
            if ($employee->role === 'super_admin') {
                $permissions[] = 'governance.manage';
                $permissions[] = 'governance.audit.read';
            }
        }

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
            'permissions' => $permissions,
            'mfa_enrollment_required' => $enrollment,
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $employee = $request->attributes->get('workforce.employee');
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);

        $staff = $this->access->directory(DB::table('employees')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('branches', 'branches.id', '=', 'employees.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'employees.team_id'), $employee);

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
}
