<?php

namespace App\Http\Controllers;

use App\Identity\EmployeeLifecycle;
use App\Identity\InvitationService;
use App\Identity\WorkforceAccess;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class EmployeeController
{
    public function __construct(private WorkforceAccess $access, private EmployeeLifecycle $employees) {}

    public function options(Request $request): JsonResponse
    {
        $actor = $this->manager($request);
        $branches = $this->access->branches($actor)->orderBy('name')->get(['id', 'name']);
        $teams = $this->access->teams($actor)->orderBy('name')->get(['id', 'branch_id', 'name']);

        $roles = $this->access->manageableRoles($actor);

        return response()->json(['data' => [
            'roles' => $roles, 'team_required_roles' => array_values(array_filter($roles, $this->access->requiresTeam(...))),
            'branches' => $branches, 'teams' => $teams,
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->manager($request);
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        $page = $this->access->directory(DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id'), $actor)
            ->whereIn('employees.role', $this->access->manageableRoles($actor))
            ->orderBy('users.name')->orderBy('employees.id')->paginate(25, [
                'employees.id', 'users.name', 'users.email_verified_at', 'employees.role',
                'employees.branch_id', 'employees.team_id', 'employees.extension', 'employees.active', 'employees.revision', 'employees.manual_dial_enabled',
            ], page: $input['page'] ?? 1);

        return response()->json([
            'data' => $page->getCollection()->map(fn (stdClass $employee) => $this->summary($employee))->all(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, string $employee): JsonResponse
    {
        $record = $this->employees->managed($this->manager($request), $employee);
        $user = User::findOrFail($record->user_id);
        $record->name = $user->name;
        $record->email_verified_at = $user->email_verified_at;
        $history = DB::table('employee_memberships')->where('employee_id', $employee)->orderBy('id')
            ->get(['branch_id', 'team_id', 'role', 'started_at', 'ended_at']);
        $actor = $request->attributes->get('workforce.employee');
        if ($actor->branch_id !== null) {
            $history = $history->where('branch_id', $actor->branch_id)->values();
        }
        $branchName = $record->branch_id ? DB::table('branches')->where('id', $record->branch_id)->value('name') : null;
        $teamName = $record->team_id ? DB::table('teams')->where('id', $record->team_id)->value('name') : null;
        $storedRestrictions = isset($record->restrictions) && is_string($record->restrictions)
            ? json_decode($record->restrictions, true)
            : null;
        $restrictions = is_array($storedRestrictions)
            ? $storedRestrictions
            : $this->access->defaultRestrictions($record->role, $branchName, $teamName);

        return response()->json(['data' => $this->summary($record) + [
            'email' => $user->email,
            'endpoint' => $record->endpoint === null ? null : Crypt::decryptString($record->endpoint),
            'restrictions' => $restrictions,
            'access_points' => $this->access->permissions($record),
            'manual_dial_enabled' => (bool) $record->manual_dial_enabled,
            'memberships' => $history->map(fn ($entry) => [
                ...((array) $entry),
                'started_at' => Carbon::parse($entry->started_at, 'UTC')->toISOString(),
                'ended_at' => $entry->ended_at ? Carbon::parse($entry->ended_at, 'UTC')->toISOString() : null,
            ]),
        ]]);
    }

    public function invite(Request $request): JsonResponse
    {
        $this->manager($request);
        $input = $this->input($request, invite: true);
        $input['email'] = Str::lower($input['email']);
        $created = $this->employees->invite($request->user(), $input);

        return response()->json(['data' => [
            'id' => $created['id'],
            'invitation_token' => InvitationService::expose($created['invitation_token'], $created['invitation_mailed']),
            'invitation_mailed' => $created['invitation_mailed'],
        ]], 201);
    }

    public function update(Request $request, string $employee): Response
    {
        $this->manager($request);
        $this->employees->update($request->user(), $employee, $this->input($request));

        return response()->noContent();
    }

    public function deactivate(Request $request, string $employee): Response
    {
        $this->manager($request);
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:500'],
        ]);
        $this->employees->deactivate($request->user(), $employee, $input['revision'], $input['reason']);

        return response()->noContent();
    }

    public function resend(Request $request, string $employee): JsonResponse
    {
        $this->manager($request);
        $issued = $this->employees->resend($request->user(), $employee);

        return response()->json(['data' => [
            'invitation_token' => InvitationService::expose($issued['token'], $issued['mailed']),
            'invitation_mailed' => $issued['mailed'],
        ]], 202);
    }

    private function manager(Request $request): stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), 'workforce.manage');
    }

    private function input(Request $request, bool $invite = false): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'role' => ['required', 'string', 'max:24'],
            'branch_id' => ['required', 'string', 'max:48'],
            'team_id' => ['nullable', 'string', 'max:48'],
            'endpoint' => ['nullable', 'string', 'max:150', 'regex:/\A(?:\+[1-9][0-9]{6,14}|sip:[A-Za-z0-9._+%-]+@[A-Za-z0-9.-]+(?::[0-9]{1,5})?)\z/'],
            'manual_dial_enabled' => ['sometimes', 'boolean'],
            ...($invite ? ['email' => ['required', 'email', 'max:254']] : [
                'revision' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:500'],
            ]),
        ], [
            'endpoint.regex' => 'Enter the call endpoint with + and the country code, for example +918047286302, or as a SIP address such as sip:desk@example.com.',
        ]);
    }

    private function summary(stdClass $employee): array
    {
        return [
            'id' => $employee->id, 'name' => $employee->name, 'role' => $employee->role,
            'branch_id' => $employee->branch_id, 'team_id' => $employee->team_id,
            'extension' => $employee->extension, 'revision' => (int) $employee->revision,
            'manual_dial_enabled' => (bool) $employee->manual_dial_enabled,
            'status' => ! $employee->active ? 'offboarded' : ($employee->email_verified_at ? 'active' : 'invited'),
        ];
    }
}
