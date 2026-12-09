<?php

namespace App\Http\Controllers;

use App\Identity\BrowserIdentity;
use App\Identity\WorkforceAccess;
use Illuminate\Database\Query\Builder;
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
        $permissions = $enrollment ? [] : $this->access->permissions($employee, $this->identity->demo($request));

        return response()->json(['data' => [
            'employee_id' => $employee->id,
            'name' => $request->user()->name,
            'firebase_uid' => $request->user()->firebase_uid,
            'firebase_session_expires_at' => $request->session()->get('identity.firebase_expires_at'),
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
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        $page = $this->directory($request)->orderBy('users.name')->orderBy('employees.id')
            ->paginate(25, page: $input['page'] ?? 1);

        return response()->json([
            'data' => $page->getCollection()->map($this->member(...))->all(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $employee): JsonResponse
    {
        $record = $this->directory($request)->where('employees.id', $employee)->firstOrFail();

        return response()->json(['data' => $this->member($record)]);
    }

    private function directory(Request $request): Builder
    {
        $actor = $this->access->authorize($request->attributes->get('workforce.employee'), 'directory.read');

        return $this->access->directory(DB::table('employees')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('branches', 'branches.id', '=', 'employees.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'employees.team_id'), $actor)
            ->select(['employees.id as employee_id', 'users.name', 'employees.role', 'branches.name as branch',
                'teams.name as team', 'employees.extension', 'employees.active']);
    }

    private function member(stdClass $member): array
    {
        return ['employee_id' => $member->employee_id, 'name' => $member->name, 'role' => $member->role,
            'branch' => $member->branch, 'team' => $member->team, 'extension' => $member->extension,
            'active' => (bool) $member->active];
    }
}
