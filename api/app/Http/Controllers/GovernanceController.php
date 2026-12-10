<?php

namespace App\Http\Controllers;

use App\Identity\EmployeeLifecycle;
use App\Identity\InvitationService;
use App\Identity\SuperAdminGovernance;
use App\Identity\WorkforceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class GovernanceController
{
    public function __construct(private WorkforceAccess $access) {}

    public function administrators(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $page = $this->page($request);
        $result = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.organization_id', $actor->organization_id)
            ->where('employees.role', 'super_admin')
            ->orderBy('users.name')->orderBy('employees.id')->paginate(25, [
                'employees.id', 'employees.active', 'employees.revision', 'users.name', 'users.email',
                'users.email_verified_at', 'users.mfa_confirmed_at',
            ], page: $page);

        return $this->paginated($result, fn (stdClass $entry): array => [
            'id' => $entry->id, 'name' => $entry->name, 'email' => $entry->email,
            'revision' => (int) $entry->revision,
            'status' => match (true) {
                ! (bool) $entry->active => 'deactivated',
                $entry->email_verified_at === null => 'invited',
                ! config('identity.require_mfa') => 'ready',
                $entry->mfa_confirmed_at === null => 'mfa_pending',
                default => 'ready',
            },
        ]);
    }

    public function audit(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($request->attributes->get('workforce.employee'), 'governance.audit.read');
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'target_employee_id' => ['sometimes', 'string', 'max:48'],
        ]);
        $result = DB::table('privileged_audit')->where('organization_id', $actor->organization_id)
            ->when($input['target_employee_id'] ?? null, fn ($query, $target) => $query->where('target_employee_id', $target))
            ->orderByDesc('id')->paginate(25, page: $input['page'] ?? 1);

        return $this->paginated($result, fn (stdClass $entry): array => [
            'id' => $entry->entry_key, 'actor_employee_id' => $entry->actor_employee_id, 'actor_role' => $entry->actor_role,
            'action' => $entry->action, 'target_employee_id' => $entry->target_employee_id, 'reason' => $entry->reason,
            'target_type' => $entry->structure_type ?? 'employee',
            'target_id' => $entry->structure_id ?? $entry->target_employee_id,
            'occurred_at' => Carbon::parse($entry->occurred_at, 'UTC')->toISOString(),
            'scope' => ['organization_id' => $entry->organization_id, 'branch_id' => $entry->branch_id, 'team_id' => $entry->team_id],
        ]);
    }

    public function invite(Request $request, SuperAdminGovernance $governance): JsonResponse
    {
        $this->actor($request);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'email' => ['required', 'email', 'max:254'],
            'reason' => $this->reasonRules(),
        ]);
        $created = $governance->invite($request->user(), $input['name'], Str::lower($input['email']), $input['reason']);

        return response()->json(['data' => [
            'id' => $created['id'],
            'invitation_token' => InvitationService::expose($created['invitation_token'], $created['invitation_mailed']),
            'invitation_mailed' => $created['invitation_mailed'],
        ]], 201);
    }

    public function resend(Request $request, string $employee, SuperAdminGovernance $governance): JsonResponse
    {
        $this->actor($request);
        $input = $request->validate(['reason' => $this->reasonRules()]);
        $issued = $governance->resend($request->user(), $employee, $input['reason']);

        return response()->json(['data' => [
            'invitation_token' => InvitationService::expose($issued['token'], $issued['mailed']),
            'invitation_mailed' => $issued['mailed'],
        ]], 202);
    }

    public function deactivate(Request $request, string $employee, EmployeeLifecycle $employees): Response
    {
        $this->actor($request);
        $input = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'reason' => $this->reasonRules()]);
        $employees->deactivateSuperAdmin($request->user(), $employee, $input['revision'], $input['reason']);

        return response()->noContent();
    }

    private function actor(Request $request): stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), 'governance.manage');
    }

    private function reasonRules(): array
    {
        return ['required', 'string', 'max:500'];
    }

    private function page(Request $request): int
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);

        return $input['page'] ?? 1;
    }

    private function paginated(LengthAwarePaginator $result, callable $row): JsonResponse
    {
        return response()->json([
            'data' => $result->getCollection()->map($row)->all(),
            'meta' => ['page' => $result->currentPage(), 'per_page' => $result->perPage(), 'total' => $result->total()],
        ]);
    }
}
