<?php

namespace App\Identity;

use App\Crm\SpreadsheetReader;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

final class OrganizationBulkSetup
{
    public const MAX_BYTES = 2_097_152;

    public const MAX_ROWS = 1000;

    public const EXPIRY_HOURS = 24;

    private const ENDPOINT_REGEX = '/\A(?:\+[1-9][0-9]{6,14}|sip:[A-Za-z0-9._+%-]+@[A-Za-z0-9.-]+(?::[0-9]{1,5})?)\z/';

    private const TEMPLATE_HEADERS = [
        'branch',
        'branch_location',
        'branch_description',
        'branch_capacity',
        'branch_admin_email',
        'department',
        'department_description',
        'department_leader_email',
        'team',
        'team_description',
        'team_capacity',
        'team_leader_email',
        'worker_name',
        'worker_email',
        'role',
        'call_endpoint',
        'extension',
        'restrictions',
        'access_points',
        'notes',
    ];

    private const HEADER_ALIASES = [
        'branch' => 'branch',
        'branch_name' => 'branch',
        'branch_location' => 'branch_location',
        'location' => 'branch_location',
        'branch_description' => 'branch_description',
        'branch_capacity' => 'branch_capacity',
        'branch_member_capacity' => 'branch_capacity',
        'branch_admin_email' => 'branch_admin_email',
        'branch_leader_email' => 'branch_admin_email',
        'department' => 'department',
        'department_name' => 'department',
        'department_description' => 'department_description',
        'department_leader_email' => 'department_leader_email',
        'team' => 'team',
        'team_name' => 'team',
        'team_description' => 'team_description',
        'team_capacity' => 'team_capacity',
        'team_member_capacity' => 'team_capacity',
        'team_leader_email' => 'team_leader_email',
        'worker_name' => 'worker_name',
        'name' => 'worker_name',
        'employee_name' => 'worker_name',
        'full_name' => 'worker_name',
        'member_name' => 'worker_name',
        'worker_email' => 'worker_email',
        'email' => 'worker_email',
        'employee_email' => 'worker_email',
        'member_email' => 'worker_email',
        'role' => 'role',
        'worker_role' => 'role',
        'employee_role' => 'role',
        'call_endpoint' => 'call_endpoint',
        'endpoint' => 'call_endpoint',
        'access_endpoint' => 'call_endpoint',
        'phone_endpoint' => 'call_endpoint',
        'extension' => 'extension',
        'ext' => 'extension',
        'restrictions' => 'restrictions',
        'restriction' => 'restrictions',
        'scope_restriction' => 'restrictions',
        'access_restrictions' => 'restrictions',
        'access_points' => 'access_points',
        'access_point' => 'access_points',
        'accessing_points' => 'access_points',
        'permissions' => 'access_points',
        'notes' => 'notes',
        'reason' => 'notes',
        'note' => 'notes',
    ];

    private const ROLE_ALIASES = [
        'super_admin' => 'super_admin',
        'super admin' => 'super_admin',
        'superadmin' => 'super_admin',
        'branch_admin' => 'branch_admin',
        'branch admin' => 'branch_admin',
        'branchadmin' => 'branch_admin',
        'team_leader' => 'team_leader',
        'team leader' => 'team_leader',
        'teamleader' => 'team_leader',
        'team lead' => 'team_leader',
        'employee' => 'employee',
        'member' => 'employee',
        'worker' => 'employee',
        'agent' => 'employee',
        'staff' => 'employee',
    ];

    private const RESTRICTION_FLAGS = [
        'no_crm_import' => 'crm.import',
        'no_manual_dial' => 'telephony.manual_dial',
        'no_privacy_export' => 'privacy.manage',
        'no_privacy' => 'privacy.manage',
        'no_crm_intake' => 'crm.intake',
        'no_crm_assign' => 'crm.assign',
        'no_schedule_manage' => 'schedule.manage',
        'no_notification_manage' => 'notification.manage',
    ];

    public function __construct(
        private WorkforceAccess $access,
        private EmployeeLifecycle $employees,
        private PrivilegedAudit $audit,
        private SpreadsheetReader $reader,
    ) {}

    public function templateResponse(string $format): StreamedResponse
    {
        $format = strtolower($format);
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 422, 'Template format must be csv or xlsx.');

        $rows = $this->templateRows();

        if ($format === 'csv') {
            return new StreamedResponse(function () use ($rows): void {
                $handle = fopen('php://output', 'wb');
                fwrite($handle, "\xEF\xBB\xBF");
                foreach ($rows as $row) {
                    fputcsv($handle, $row, ',', '"', '');
                }
                fclose($handle);
            }, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="organization-setup-template.csv"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $xlsx = $this->buildTemplateXlsx($rows, $this->referenceRows());

        return new StreamedResponse(function () use ($xlsx): void {
            echo $xlsx;
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="organization-setup-template.xlsx"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function preview(stdClass $actor, array $input, UploadedFile $file): array
    {
        if ($file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'The file is larger than 2 MB.']);
        }
        $format = $this->reader->format($file->getClientOriginalName(), $file->getMimeType());
        $sheet = $this->reader->rows($file->getRealPath(), $format);
        $headers = $this->normalizeHeaders(array_shift($sheet) ?? []);
        foreach (['branch', 'role', 'worker_name', 'worker_email'] as $required) {
            if (! in_array($required, $headers, true)) {
                throw ValidationException::withMessages([
                    'file' => 'The header row must include: branch, role, worker_name, worker_email (plus optional department, team, restrictions, access_points, call_endpoint).',
                ]);
            }
        }
        $rows = array_values(array_filter($sheet, fn ($row) => array_filter($row, fn ($cell) => trim((string) $cell) !== '') !== []));
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The file has no data rows below the header.']);
        }
        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']);
        }

        return DB::transaction(function () use ($actor, $input, $file, $format, $headers, $rows): array {
            $this->lockOrganization($actor);
            $existing = DB::table('organization_import_batches')
                ->where('created_by', $actor->id)
                ->where('request_id', $input['request_id'])
                ->first();
            if ($existing !== null) {
                return $this->batchSummary($existing) + ['replayed' => true];
            }

            $batchId = $this->storePreview($actor, $input, $file, $format, $headers, $rows);
            $this->audit->structure($actor, 'organization', $batchId, null, 'bulk_setup_previewed', 'Organization bulk setup spreadsheet previewed');
            $stored = DB::table('organization_import_batches')->where('id', $batchId)->first();

            return $this->batchSummary($stored) + ['replayed' => false];
        }, 3);
    }

    public function commit(User $actorUser, stdClass $actor, string $id): array
    {
        return DB::transaction(function () use ($actorUser, $actor, $id): array {
            $this->lockOrganization($actor);
            $batch = DB::table('organization_import_batches')
                ->where('organization_id', $actor->organization_id)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();
            abort_unless($batch, 404);
            if ($batch->status === 'committed') {
                return ['replayed' => true] + $this->batchSummary($batch);
            }
            abort_if($batch->status === 'expired' || strtotime($batch->expires_at) < time(), 410,
                'This preview expired. Upload the spreadsheet again.');

            $result = $this->applyBatch($actorUser, $actor, $batch);
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('organization_import_batches')->where('id', $id)->update([
                'status' => 'committed',
                'committed_at' => $now,
                'result' => json_encode($result['counts'], JSON_THROW_ON_ERROR),
            ]);
            $this->audit->structure($actor, 'organization', $id, null, 'bulk_setup_committed', 'Loaded organization structure and workers from spreadsheet '.$batch->filename);
            $stored = DB::table('organization_import_batches')->where('id', $id)->first();

            return ['replayed' => false, 'invitations' => $result['invitations']] + $this->batchSummary($stored);
        }, 3);
    }

    public function list(stdClass $actor, int $page = 1): LengthAwarePaginator
    {
        $paginator = DB::table('organization_import_batches')
            ->join('employees', 'employees.id', '=', 'organization_import_batches.created_by')
            ->join('users', 'users.id', '=', 'employees.user_id')
            ->where('organization_import_batches.organization_id', $actor->organization_id)
            ->orderByDesc('organization_import_batches.created_at')
            ->orderByDesc('organization_import_batches.id')
            ->paginate(15, ['organization_import_batches.*', 'users.name as created_by_name'], 'page', $page);
        $paginator->getCollection()->transform(fn (stdClass $row) => $this->batchSummary($row));

        return $paginator;
    }

    public function show(stdClass $actor, string $id): array
    {
        $batch = DB::table('organization_import_batches')
            ->where('organization_id', $actor->organization_id)
            ->where('id', $id)
            ->first();
        abort_unless($batch, 404);

        return $this->batchSummary($batch) + [
            'expired' => $batch->status === 'preview' && strtotime($batch->expires_at) < time(),
        ];
    }

    public function rows(stdClass $actor, string $id, int $page): array
    {
        $this->show($actor, $id);
        $paginator = DB::table('organization_import_rows')
            ->where('batch_id', $id)
            ->orderBy('row_number')
            ->paginate(50, ['id', 'row_number', 'status', 'action', 'errors', 'payload', 'employee_id', 'branch_id', 'department_id', 'team_id'], 'page', $page);

        return [
            'data' => array_map(fn (stdClass $row) => [
                'id' => $row->id,
                'row_number' => (int) $row->row_number,
                'status' => $row->status,
                'action' => $row->action,
                'employee_id' => $row->employee_id,
                'branch_id' => $row->branch_id,
                'department_id' => $row->department_id,
                'team_id' => $row->team_id,
                'errors' => $row->errors === null ? [] : array_values((array) json_decode((string) $row->errors, true, flags: JSON_THROW_ON_ERROR)),
                'payload' => $row->payload === null ? null : json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR),
            ], $paginator->items()),
            'meta' => ['page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
        ];
    }

    private function storePreview(stdClass $actor, array $input, UploadedFile $file, string $format, array $headers, array $rows): string
    {
        $batchId = (string) Str::ulid();
        $now = now('UTC');
        $totals = [
            'total' => 0,
            'accepted' => 0,
            'update' => 0,
            'structure_only' => 0,
            'unchanged' => 0,
            'duplicate' => 0,
            'rejected' => 0,
        ];
        $existingBranches = DB::table('branches')->where('organization_id', $actor->organization_id)->get()
            ->mapWithKeys(fn (stdClass $b) => [mb_strtolower($b->name) => $b])->all();
        $existingDepartments = DB::table('departments')
            ->join('branches', 'branches.id', '=', 'departments.branch_id')
            ->where('branches.organization_id', $actor->organization_id)
            ->get(['departments.*', 'branches.name as branch_name'])
            ->mapWithKeys(fn (stdClass $d) => [mb_strtolower($d->branch_name).'|'.mb_strtolower($d->name) => $d])->all();
        $existingTeams = DB::table('teams')
            ->join('branches', 'branches.id', '=', 'teams.branch_id')
            ->leftJoin('departments', 'departments.id', '=', 'teams.department_id')
            ->where('branches.organization_id', $actor->organization_id)
            ->get(['teams.*', 'branches.name as branch_name', 'departments.name as department_name'])
            ->mapWithKeys(fn (stdClass $t) => [mb_strtolower($t->branch_name).'|'.mb_strtolower($t->name) => $t])->all();

        $seenEmails = [];
        $seenExtensions = [];
        $teamDepartments = [];
        $plannedBranches = [];
        $plannedDepartments = [];
        $plannedTeams = [];
        $records = [];

        foreach ($rows as $index => $cells) {
            $totals['total']++;
            $line = $index + 2;
            $result = $this->parseRow(
                $actor,
                $headers,
                $cells,
                $line,
                $seenEmails,
                $seenExtensions,
                $teamDepartments,
                $existingBranches,
                $existingDepartments,
                $existingTeams,
            );
            $totals[$result['status']]++;
            if (in_array($result['status'], ['accepted', 'update', 'structure_only'], true) && $result['payload'] !== null) {
                $p = $result['payload'];
                if ($p['branch'] !== null && ! isset($existingBranches[mb_strtolower($p['branch'])])) {
                    $plannedBranches[mb_strtolower($p['branch'])] = true;
                }
                if ($p['branch'] !== null && $p['department'] !== null && ! isset($existingDepartments[mb_strtolower($p['branch']).'|'.mb_strtolower($p['department'])])) {
                    $plannedDepartments[mb_strtolower($p['branch']).'|'.mb_strtolower($p['department'])] = true;
                }
                if ($p['branch'] !== null && $p['team'] !== null && ! isset($existingTeams[mb_strtolower($p['branch']).'|'.mb_strtolower($p['team'])])) {
                    $plannedTeams[mb_strtolower($p['branch']).'|'.mb_strtolower($p['team'])] = true;
                }
            }
            $records[] = $result + ['row_number' => $line];
        }

        $summary = [
            'branches_to_create' => count($plannedBranches),
            'departments_to_create' => count($plannedDepartments),
            'teams_to_create' => count($plannedTeams),
            'workers_to_invite' => $totals['accepted'],
            'workers_to_update' => $totals['update'],
        ];

        DB::table('organization_import_batches')->insert([
            'id' => $batchId,
            'organization_id' => $actor->organization_id,
            'created_by' => $actor->id,
            'request_id' => $input['request_id'],
            'filename' => mb_substr($file->getClientOriginalName(), 0, 200),
            'format' => $format,
            'size_bytes' => $file->getSize(),
            'status' => 'preview',
            'totals' => json_encode($totals, JSON_THROW_ON_ERROR),
            'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            'created_at' => $now->format('Y-m-d H:i:s.u'),
            'expires_at' => $now->copy()->addHours(self::EXPIRY_HOURS)->format('Y-m-d H:i:s.u'),
        ]);

        foreach (array_chunk($records, 100) as $chunk) {
            DB::table('organization_import_rows')->insert(array_map(fn (array $record) => [
                'id' => (string) Str::ulid(),
                'batch_id' => $batchId,
                'row_number' => $record['row_number'],
                'status' => $record['status'],
                'action' => $record['action'],
                'errors' => json_encode($record['errors'], JSON_THROW_ON_ERROR),
                'payload' => $record['payload'] === null ? null : json_encode($record['payload'], JSON_THROW_ON_ERROR),
                'employee_id' => $record['employee_id'] ?? null,
                'branch_id' => null,
                'department_id' => null,
                'team_id' => null,
            ], $chunk));
        }

        return $batchId;
    }

    private function parseRow(
        stdClass $actor,
        array $headers,
        array $cells,
        int $line,
        array &$seenEmails,
        array &$seenExtensions,
        array &$teamDepartments,
        array $existingBranches,
        array $existingDepartments,
        array $existingTeams,
    ): array {
        $values = [];
        foreach ($headers as $index => $header) {
            $values[$header] = trim((string) ($cells[$index] ?? ''));
        }
        $errors = [];
        foreach ($values as $value) {
            if ($value !== '' && preg_match('/^[=@]/', $value)) {
                return ['status' => 'rejected', 'action' => 'skip', 'errors' => ['A cell starts with a formula character (= or @). Replace it with a plain value.'], 'payload' => null];
            }
        }

        $branchName = $this->nullableText($values['branch'] ?? '', 150);
        $branchLocation = $this->nullableText($values['branch_location'] ?? '', 150);
        $branchDescription = $this->nullableText($values['branch_description'] ?? '', 500);
        $branchCapacity = $this->parseCapacity($values['branch_capacity'] ?? '', 'branch_capacity', $errors);
        $branchAdminEmail = $this->parseOptionalEmail($values['branch_admin_email'] ?? '', 'branch_admin_email', $errors);

        $departmentName = $this->nullableText($values['department'] ?? '', 150);
        $departmentDescription = $this->nullableText($values['department_description'] ?? '', 500);
        $departmentLeaderEmail = $this->parseOptionalEmail($values['department_leader_email'] ?? '', 'department_leader_email', $errors);

        $teamName = $this->nullableText($values['team'] ?? '', 150);
        $teamDescription = $this->nullableText($values['team_description'] ?? '', 500);
        $teamCapacity = $this->parseCapacity($values['team_capacity'] ?? '', 'team_capacity', $errors);
        $teamLeaderEmail = $this->parseOptionalEmail($values['team_leader_email'] ?? '', 'team_leader_email', $errors);

        $workerName = $this->nullableText($values['worker_name'] ?? '', 150);
        $rawEmail = trim((string) ($values['worker_email'] ?? ''));
        $workerEmail = $rawEmail === '' ? null : mb_strtolower($rawEmail);
        $rawRole = trim((string) ($values['role'] ?? ''));
        $role = $rawRole === '' ? null : (self::ROLE_ALIASES[mb_strtolower(preg_replace('/\s+/', ' ', $rawRole) ?? $rawRole)] ?? '__invalid__');
        $notes = $this->nullableText($values['notes'] ?? '', 500);

        $isStructureOnly = $workerName === null && $workerEmail === null && $role === null;
        if ($isStructureOnly) {
            if ($branchName === null) {
                $errors[] = 'Provide a branch name or worker details for this row.';
            }
            if (($departmentName !== null || $teamName !== null) && $branchName === null) {
                $errors[] = 'Departments and teams require a branch name.';
            }
        } else {
            if ($workerName === null) {
                $errors[] = 'worker_name is required when adding or updating a worker.';
            }
            if ($workerEmail === null || ! filter_var($workerEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($workerEmail) > 254) {
                $errors[] = 'worker_email must be a valid email address.';
            }
            if ($role === null || $role === '__invalid__') {
                $errors[] = 'role must be one of: super_admin, branch_admin, team_leader, employee.';
            }
        }

        if ($role !== null && $role !== '__invalid__') {
            if ($role === 'super_admin') {
                if ($branchName !== null || $teamName !== null) {
                    $errors[] = 'Super Admin has organization-wide access. Leave branch and team blank.';
                }
            } elseif ($role === 'branch_admin') {
                if ($branchName === null) {
                    $errors[] = 'Branch Admin requires a branch name.';
                }
                if ($teamName !== null) {
                    $errors[] = 'Branch Admin has branch-wide scope and cannot belong to a single team.';
                }
            } else {
                if ($branchName === null) {
                    $errors[] = ucfirst(str_replace('_', ' ', $role)).' requires a branch name.';
                }
                if ($teamName === null) {
                    $errors[] = ucfirst(str_replace('_', ' ', $role)).' requires a team name.';
                }
            }
        }

        if ($departmentName !== null && $branchName === null) {
            $errors[] = 'department requires a branch name.';
        }
        if ($branchName !== null && $teamName !== null && $departmentName !== null) {
            $teamKey = mb_strtolower($branchName).'|'.mb_strtolower($teamName);
            if (isset($teamDepartments[$teamKey]) && $teamDepartments[$teamKey] !== mb_strtolower($departmentName)) {
                $errors[] = "Team \"{$teamName}\" in branch \"{$branchName}\" is listed under conflicting departments.";
            } else {
                $teamDepartments[$teamKey] = mb_strtolower($departmentName);
            }
        }

        $rawEndpoint = trim((string) ($values['call_endpoint'] ?? ''));
        $callEndpoint = $rawEndpoint === ''
            ? null
            : (stripos($rawEndpoint, 'sip:') === 0
                ? preg_replace('/\s+/', '', $rawEndpoint)
                : preg_replace('/[\s()\-.]/', '', $rawEndpoint));
        if ($callEndpoint !== null) {
            if ($isStructureOnly) {
                $errors[] = 'call_endpoint can only be set on rows with a worker.';
            } elseif (! preg_match(self::ENDPOINT_REGEX, $callEndpoint)) {
                $errors[] = 'call_endpoint must start with + and country code (e.g. +919876543210) or be a SIP address (sip:desk@example.com).';
            }
        }

        $rawExtension = trim((string) ($values['extension'] ?? ''));
        $extension = $rawExtension === '' ? null : $rawExtension;
        if ($extension !== null) {
            if ($isStructureOnly || ($role !== null && ! $this->access->requiresTeam($role))) {
                $errors[] = 'extension is only supported for Team Leaders and Employees.';
            } elseif (! preg_match('/^\d{1,16}$/', $extension)) {
                $errors[] = 'extension must contain only digits (up to 16 digits).';
            } elseif (isset($seenExtensions[$extension])) {
                $errors[] = "Extension {$extension} is repeated from row {$seenExtensions[$extension]}.";
            }
        }

        $accessPoints = [];
        $restrictions = null;
        if (! $isStructureOnly && $role !== null && $role !== '__invalid__') {
            $accessPoints = $this->parseAccessPoints($values['access_points'] ?? '', $role, $errors);
            $restrictions = $this->parseRestrictions($values['restrictions'] ?? '', $role, $branchName, $teamName, $errors);
            if ($restrictions !== null && $restrictions['denied_permissions'] !== []) {
                $accessPoints = array_values(array_diff($accessPoints, array_diff($restrictions['denied_permissions'], ['workspace.read'])));
            }
        }

        if ($workerEmail !== null && isset($seenEmails[$workerEmail])) {
            return [
                'status' => 'duplicate',
                'action' => 'skip',
                'errors' => ["Duplicate worker email {$workerEmail}; already listed on row {$seenEmails[$workerEmail]}."],
                'payload' => null,
            ];
        }

        if ($errors !== []) {
            return ['status' => 'rejected', 'action' => 'skip', 'errors' => $errors, 'payload' => null];
        }

        if ($workerEmail !== null) {
            $seenEmails[$workerEmail] = $line;
        }
        if ($extension !== null) {
            $seenExtensions[$extension] = $line;
        }

        $payload = [
            'branch' => $branchName,
            'branch_location' => $branchLocation,
            'branch_description' => $branchDescription,
            'branch_capacity' => $branchCapacity,
            'branch_admin_email' => $branchAdminEmail ?? ($role === 'branch_admin' ? $workerEmail : null),
            'department' => $departmentName,
            'department_description' => $departmentDescription,
            'department_leader_email' => $departmentLeaderEmail,
            'team' => $teamName,
            'team_description' => $teamDescription,
            'team_capacity' => $teamCapacity,
            'team_leader_email' => $teamLeaderEmail ?? ($role === 'team_leader' ? $workerEmail : null),
            'worker_name' => $workerName,
            'worker_email' => $workerEmail,
            'role' => $role,
            'call_endpoint' => $callEndpoint,
            'extension' => $extension,
            'restrictions' => $restrictions,
            'access_points' => $accessPoints,
            'notes' => $notes,
        ];

        if ($isStructureOnly) {
            return ['status' => 'structure_only', 'action' => 'create_structure', 'errors' => [], 'payload' => $payload];
        }

        $existingUser = User::where('email', $workerEmail)->first();
        if ($existingUser !== null) {
            $existingEmployee = DB::table('employees')->where('user_id', $existingUser->id)->first();
            if ($existingEmployee === null || $existingEmployee->organization_id !== $actor->organization_id) {
                return ['status' => 'rejected', 'action' => 'skip', 'errors' => ['This email belongs to another workspace and cannot be imported.'], 'payload' => null];
            }
            if (! $existingEmployee->active) {
                return ['status' => 'rejected', 'action' => 'skip', 'errors' => ['This email belongs to an offboarded employee.'], 'payload' => null];
            }
            if ($existingEmployee->id === $actor->id || ($existingEmployee->role === 'super_admin' && $role !== 'super_admin')) {
                return [
                    'status' => 'unchanged',
                    'action' => 'skip',
                    'employee_id' => $existingEmployee->id,
                    'errors' => [$existingEmployee->id === $actor->id
                        ? 'Current Super Admin session left unchanged.'
                        : 'Existing Super Admin cannot be downgraded via spreadsheet.'],
                    'payload' => $payload,
                ];
            }
            if ($extension !== null && $extension !== $existingEmployee->extension) {
                if (DB::table('employees')->where('extension', $extension)->where('id', '!=', $existingEmployee->id)->exists()
                    || DB::table('extension_reservations')->where('extension', $extension)->where('employee_id', '!=', $existingEmployee->id)->exists()) {
                    return ['status' => 'rejected', 'action' => 'skip', 'errors' => ["Extension {$extension} is already assigned."], 'payload' => null];
                }
            }

            if ($this->workerMatches($existingUser, $existingEmployee, $payload, $existingBranches, $existingTeams)) {
                return [
                    'status' => 'unchanged',
                    'action' => 'skip',
                    'employee_id' => $existingEmployee->id,
                    'errors' => ['Already up to date in this workspace.'],
                    'payload' => $payload,
                ];
            }

            return [
                'status' => 'update',
                'action' => 'update_worker',
                'employee_id' => $existingEmployee->id,
                'errors' => [],
                'payload' => $payload,
            ];
        }

        if ($extension !== null) {
            if (DB::table('employees')->where('extension', $extension)->exists()
                || DB::table('extension_reservations')->where('extension', $extension)->exists()) {
                return ['status' => 'rejected', 'action' => 'skip', 'errors' => ["Extension {$extension} is already assigned."], 'payload' => null];
            }
        }

        return ['status' => 'accepted', 'action' => 'create_worker', 'errors' => [], 'payload' => $payload];
    }

    private function applyBatch(User $actorUser, stdClass $actor, stdClass $batch): array
    {
        $rows = DB::table('organization_import_rows')
            ->where('batch_id', $batch->id)
            ->orderBy('row_number')
            ->get();

        $branches = DB::table('branches')->where('organization_id', $actor->organization_id)->get()
            ->mapWithKeys(fn (stdClass $b) => [mb_strtolower($b->name) => $b])->all();
        $departments = DB::table('departments')
            ->join('branches', 'branches.id', '=', 'departments.branch_id')
            ->where('branches.organization_id', $actor->organization_id)
            ->get(['departments.*'])
            ->mapWithKeys(fn (stdClass $d) => [$d->branch_id.'|'.mb_strtolower($d->name) => $d])->all();
        $teams = DB::table('teams')
            ->join('branches', 'branches.id', '=', 'teams.branch_id')
            ->where('branches.organization_id', $actor->organization_id)
            ->get(['teams.*'])
            ->mapWithKeys(fn (stdClass $t) => [$t->branch_id.'|'.mb_strtolower($t->name) => $t])->all();

        $counts = [
            'branches_created' => 0,
            'branches_updated' => 0,
            'departments_created' => 0,
            'departments_updated' => 0,
            'teams_created' => 0,
            'teams_updated' => 0,
            'workers_invited' => 0,
            'workers_updated' => 0,
            'skipped' => 0,
            'total_rows' => $rows->count(),
        ];
        $invitations = [];

        foreach ($rows as $row) {
            if (! in_array($row->status, ['accepted', 'update', 'structure_only'], true) || $row->payload === null) {
                $counts['skipped']++;

                continue;
            }
            $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
            $branchId = null;
            $departmentId = null;
            $teamId = null;

            if ($payload['branch'] !== null) {
                $branchKey = mb_strtolower($payload['branch']);
                if (! isset($branches[$branchKey])) {
                    $branchId = (string) Str::ulid();
                    $record = [
                        'id' => $branchId,
                        'organization_id' => $actor->organization_id,
                        'name' => $payload['branch'],
                        'description' => $payload['branch_description'],
                        'location' => $payload['branch_location'],
                        'leader_email' => $payload['branch_admin_email'],
                        'member_capacity' => $payload['branch_capacity'],
                        'revision' => 1,
                    ];
                    DB::table('branches')->insert($record);
                    $this->audit->structure($actor, 'branches', $branchId, $branchId, 'created', 'Bulk setup: '.$batch->filename);
                    $branches[$branchKey] = (object) $record;
                    $counts['branches_created']++;
                } else {
                    $branchRow = $branches[$branchKey];
                    $branchId = $branchRow->id;
                    $updates = $this->metadataUpdates($branchRow, [
                        'description' => $payload['branch_description'],
                        'location' => $payload['branch_location'],
                        'leader_email' => $payload['branch_admin_email'],
                        'member_capacity' => $payload['branch_capacity'],
                    ]);
                    if ($updates !== []) {
                        $updates['revision'] = $branchRow->revision + 1;
                        DB::table('branches')->where('id', $branchId)->update($updates);
                        foreach ($updates as $k => $v) {
                            $branchRow->{$k} = $v;
                        }
                        $this->audit->structure($actor, 'branches', $branchId, $branchId, 'updated', 'Bulk setup: '.$batch->filename);
                        $counts['branches_updated']++;
                    }
                }
            }

            if ($payload['department'] !== null && $branchId !== null) {
                $deptKey = $branchId.'|'.mb_strtolower($payload['department']);
                if (! isset($departments[$deptKey])) {
                    $departmentId = (string) Str::ulid();
                    $record = [
                        'id' => $departmentId,
                        'branch_id' => $branchId,
                        'name' => $payload['department'],
                        'description' => $payload['department_description'],
                        'leader_email' => $payload['department_leader_email'],
                        'revision' => 1,
                    ];
                    DB::table('departments')->insert($record);
                    $this->audit->structure($actor, 'departments', $departmentId, $branchId, 'created', 'Bulk setup: '.$batch->filename);
                    $departments[$deptKey] = (object) $record;
                    $counts['departments_created']++;
                } else {
                    $deptRow = $departments[$deptKey];
                    $departmentId = $deptRow->id;
                    $updates = $this->metadataUpdates($deptRow, [
                        'description' => $payload['department_description'],
                        'leader_email' => $payload['department_leader_email'],
                    ]);
                    if ($updates !== []) {
                        $updates['revision'] = $deptRow->revision + 1;
                        DB::table('departments')->where('id', $departmentId)->update($updates);
                        foreach ($updates as $k => $v) {
                            $deptRow->{$k} = $v;
                        }
                        $this->audit->structure($actor, 'departments', $departmentId, $branchId, 'updated', 'Bulk setup: '.$batch->filename);
                        $counts['departments_updated']++;
                    }
                }
            }

            if ($payload['team'] !== null && $branchId !== null) {
                $teamKey = $branchId.'|'.mb_strtolower($payload['team']);
                if (! isset($teams[$teamKey])) {
                    $teamId = (string) Str::ulid();
                    $record = [
                        'id' => $teamId,
                        'branch_id' => $branchId,
                        'department_id' => $departmentId,
                        'name' => $payload['team'],
                        'description' => $payload['team_description'],
                        'leader_email' => $payload['team_leader_email'],
                        'member_capacity' => $payload['team_capacity'],
                        'revision' => 1,
                    ];
                    DB::table('teams')->insert($record);
                    $this->audit->structure($actor, 'teams', $teamId, $branchId, 'created', 'Bulk setup: '.$batch->filename);
                    $teams[$teamKey] = (object) $record;
                    $counts['teams_created']++;
                } else {
                    $teamRow = $teams[$teamKey];
                    $teamId = $teamRow->id;
                    $updates = $this->metadataUpdates($teamRow, [
                        'department_id' => $departmentId,
                        'description' => $payload['team_description'],
                        'leader_email' => $payload['team_leader_email'],
                        'member_capacity' => $payload['team_capacity'],
                    ]);
                    if ($updates !== []) {
                        $updates['revision'] = $teamRow->revision + 1;
                        DB::table('teams')->where('id', $teamId)->update($updates);
                        foreach ($updates as $k => $v) {
                            $teamRow->{$k} = $v;
                        }
                        $this->audit->structure($actor, 'teams', $teamId, $branchId, 'updated', 'Bulk setup: '.$batch->filename);
                        $counts['teams_updated']++;
                    }
                }
            }

            $employeeId = $row->employee_id;
            if ($row->action === 'create_worker') {
                $scope = [
                    'role' => $payload['role'],
                    'branch_id' => $payload['role'] === 'super_admin' ? null : $branchId,
                    'team_id' => $this->access->requiresTeam($payload['role']) ? $teamId : null,
                    'endpoint' => $payload['call_endpoint'] ? Crypt::encryptString($payload['call_endpoint']) : null,
                    'restrictions' => json_encode($payload['restrictions'], JSON_THROW_ON_ERROR),
                    'access_points' => json_encode($payload['access_points'], JSON_THROW_ON_ERROR),
                    'manual_dial_enabled' => in_array('telephony.manual_dial', $payload['access_points'], true),
                    'extension' => $payload['extension'],
                ];
                $created = $this->employees->createPending($actor->organization_id, $payload['worker_name'], $payload['worker_email'], $scope);
                $employeeId = $created['id'];
                $target = (object) ([
                    'id' => $employeeId,
                    'organization_id' => $actor->organization_id,
                    'branch_id' => $scope['branch_id'],
                    'team_id' => $scope['team_id'],
                ]);
                $this->audit->record(
                    $actor,
                    $target,
                    $payload['role'] === 'super_admin' ? 'super_admin.invited' : 'employee.invited',
                    $payload['notes'] ?? ('Bulk setup: '.$batch->filename)
                );
                $exposed = InvitationService::expose($created['invitation_token'], $created['invitation_mailed']);
                if ($exposed !== null) {
                    $invitations[] = [
                        'employee_id' => $employeeId,
                        'name' => $payload['worker_name'],
                        'email' => $payload['worker_email'],
                        'role' => $payload['role'],
                        'invitation_token' => $exposed,
                    ];
                }
                $counts['workers_invited']++;
            } elseif ($row->action === 'update_worker' && $employeeId !== null) {
                $current = DB::table('employees')->where('id', $employeeId)->first();
                if ($current !== null && $payload['role'] !== 'super_admin') {
                    $this->employees->update($actorUser, $employeeId, [
                        'name' => $payload['worker_name'],
                        'role' => $payload['role'],
                        'branch_id' => $branchId,
                        'team_id' => $this->access->requiresTeam($payload['role']) ? $teamId : null,
                        'endpoint' => $payload['call_endpoint'],
                        'revision' => (int) $current->revision,
                        'reason' => $payload['notes'] ?? ('Bulk setup: '.$batch->filename),
                        'restrictions' => json_encode($payload['restrictions'], JSON_THROW_ON_ERROR),
                        'access_points' => json_encode($payload['access_points'], JSON_THROW_ON_ERROR),
                        'manual_dial_enabled' => in_array('telephony.manual_dial', $payload['access_points'], true),
                    ]);
                    $counts['workers_updated']++;
                } elseif ($current !== null && $payload['role'] === 'super_admin') {
                    DB::table('employees')->where('id', $employeeId)->update([
                        'restrictions' => json_encode($payload['restrictions'], JSON_THROW_ON_ERROR),
                        'access_points' => json_encode($payload['access_points'], JSON_THROW_ON_ERROR),
                        'manual_dial_enabled' => in_array('telephony.manual_dial', $payload['access_points'], true),
                        'revision' => $current->revision + 1,
                    ]);
                    User::whereKey($current->user_id)->update(['name' => $payload['worker_name']]);
                    $counts['workers_updated']++;
                }
            }

            DB::table('organization_import_rows')->where('id', $row->id)->update([
                'branch_id' => $branchId,
                'department_id' => $departmentId,
                'team_id' => $teamId,
                'employee_id' => $employeeId,
            ]);
        }

        return ['counts' => $counts, 'invitations' => $invitations];
    }

    private function metadataUpdates(stdClass $existing, array $incoming): array
    {
        $updates = [];
        foreach ($incoming as $column => $value) {
            if ($value !== null && ($existing->{$column} ?? null) !== $value) {
                $updates[$column] = $value;
            }
        }

        return $updates;
    }

    private function workerMatches(User $user, stdClass $employee, array $payload, array $existingBranches, array $existingTeams): bool
    {
        $branchId = $payload['branch'] ? ($existingBranches[mb_strtolower($payload['branch'])]->id ?? null) : null;
        $teamId = ($payload['branch'] && $payload['team'])
            ? ($existingTeams[mb_strtolower($payload['branch']).'|'.mb_strtolower($payload['team'])]->id ?? null)
            : null;
        $endpoint = $employee->endpoint === null ? null : Crypt::decryptString($employee->endpoint);
        $storedAccess = $employee->access_points ? json_decode((string) $employee->access_points, true) : null;
        $storedRestrictions = $employee->restrictions ? json_decode((string) $employee->restrictions, true) : null;

        return $user->name === $payload['worker_name']
            && $employee->role === $payload['role']
            && $employee->branch_id === $branchId
            && $employee->team_id === $teamId
            && $endpoint === $payload['call_endpoint']
            && ($payload['extension'] === null || $employee->extension === $payload['extension'])
            && $storedAccess === $payload['access_points']
            && $storedRestrictions === $payload['restrictions'];
    }

    private function parseAccessPoints(string $raw, string $role, array &$errors): array
    {
        $roleAllowed = [...$this->access->rolePermissions($role), 'telephony.manual_dial'];
        $allKnown = $this->access->allKnownPermissions();
        $cleaned = trim($raw);
        if ($cleaned === '' || in_array(mb_strtolower($cleaned), ['all', 'default', 'role_default'], true)) {
            return $roleAllowed;
        }
        $tokens = array_values(array_unique(array_filter(array_map(
            fn (string $item) => mb_strtolower(trim($item)),
            preg_split('/[;,|]+/', $cleaned) ?: []
        ), fn (string $item) => $item !== '')));

        if ($tokens === []) {
            return $roleAllowed;
        }

        $selected = [];
        foreach ($tokens as $token) {
            if (! in_array($token, $allKnown, true)) {
                $errors[] = "Unknown access point \"{$token}\".";

                continue;
            }
            if (! in_array($token, $roleAllowed, true)) {
                $errors[] = "Role {$role} cannot be granted access point \"{$token}\".";

                continue;
            }
            $selected[] = $token;
        }

        if ($selected !== [] && ! in_array('workspace.read', $selected, true)) {
            array_unshift($selected, 'workspace.read');
        }

        return $selected;
    }

    private function parseRestrictions(string $raw, string $role, ?string $branchName, ?string $teamName, array &$errors): ?array
    {
        $defaults = $this->access->defaultRestrictions($role, $branchName, $teamName);
        $cleaned = trim($raw);
        if ($cleaned === '') {
            return $defaults;
        }
        $allKnown = $this->access->allKnownPermissions();
        $denied = $defaults['denied_permissions'];
        $rules = [];
        $tokens = array_values(array_filter(array_map(
            fn (string $item) => trim($item),
            preg_split('/[;|,]+/', $cleaned) ?: []
        ), fn (string $item) => $item !== ''));

        foreach ($tokens as $token) {
            $lower = mb_strtolower($token);
            $rules[] = $token;
            if (preg_match('/^(?:deny|no|restrict):([a-z0-9_.]+)$/', $lower, $matches)) {
                $perm = $matches[1];
                if (! in_array($perm, $allKnown, true)) {
                    $errors[] = "Unknown restricted permission \"{$perm}\" in restrictions.";
                } elseif ($perm === 'workspace.read') {
                    $errors[] = 'Cannot restrict workspace.read access.';
                } else {
                    $denied[] = $perm;
                }
            } elseif (isset(self::RESTRICTION_FLAGS[$lower])) {
                $denied[] = self::RESTRICTION_FLAGS[$lower];
            }
        }

        return [
            'scope' => $defaults['scope'],
            'mfa_required' => $defaults['mfa_required'],
            'denied_permissions' => array_values(array_unique($denied)),
            'rules' => $rules,
            'summary' => $cleaned,
        ];
    }

    private function parseCapacity(string $raw, string $field, array &$errors): ?int
    {
        if ($raw === '') {
            return null;
        }
        if (! preg_match('/^\d+$/', $raw)) {
            $errors[] = "{$field} must be a whole number between 0 and 10000.";

            return null;
        }
        $value = (int) $raw;
        if ($value > 10000) {
            $errors[] = "{$field} must not exceed 10000.";

            return null;
        }

        return $value;
    }

    private function parseOptionalEmail(string $raw, string $field, array &$errors): ?string
    {
        if ($raw === '') {
            return null;
        }
        $email = mb_strtolower($raw);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
            $errors[] = "{$field} must be a valid email address.";

            return null;
        }

        return $email;
    }

    private function nullableText(string $value, int $limit): ?string
    {
        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $limit);
    }

    private function normalizeHeaders(array $row): array
    {
        $headers = [];
        foreach ($row as $cell) {
            $key = preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim((string) $cell))) ?? '';
            $key = trim($key, '_');
            $headers[] = self::HEADER_ALIASES[$key] ?? $key;
        }
        foreach ($headers as $header) {
            if ($header === '' || ! preg_match('/^[a-z0-9_]+$/', $header)) {
                throw ValidationException::withMessages(['file' => 'Every header column needs a valid name.']);
            }
        }
        if (count(array_unique($headers)) !== count($headers)) {
            throw ValidationException::withMessages(['file' => 'The header row repeats a column name.']);
        }

        return $headers;
    }

    private function batchSummary(stdClass $batch): array
    {
        $decode = fn ($value) => is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value;

        return [
            'id' => $batch->id,
            'filename' => $batch->filename,
            'format' => $batch->format,
            'status' => $batch->status,
            'totals' => $decode($batch->totals) ?? [],
            'summary' => $decode($batch->summary ?? null),
            'result' => $decode($batch->result ?? null),
            'expires_at' => $batch->expires_at,
            'committed_at' => $batch->committed_at ?? null,
            'created_at' => $batch->created_at ?? null,
            'created_by_name' => $batch->created_by_name ?? null,
        ];
    }

    private function lockOrganization(stdClass $actor): void
    {
        DB::table('organizations')->where('id', $actor->organization_id)->lockForUpdate()->first();
    }

    private function templateRows(): array
    {
        return [
            self::TEMPLATE_HEADERS,
            [
                'Bengaluru Hub',
                'Bengaluru, India',
                'South India customer operations and inbound desk',
                '40',
                'mira.iyer@company.test',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                'Mira Iyer',
                'mira.iyer@company.test',
                'branch_admin',
                '+918047286301',
                '',
                'branch_only; mfa_required; no_governance; no_branch_create',
                implode('; ', $this->access->rolePermissions('branch_admin')),
                'Branch Admin for Bengaluru Hub',
            ],
            [
                'Bengaluru Hub',
                'Bengaluru, India',
                'South India customer operations and inbound desk',
                '40',
                'mira.iyer@company.test',
                'Customer Intake',
                'Handles first-response enquiries and qualification',
                'arjun.nair@company.test',
                'Inbound Desk',
                'Answers incoming calls and qualifies new leads',
                '15',
                'arjun.nair@company.test',
                'Arjun Nair',
                'arjun.nair@company.test',
                'team_leader',
                '+918047286302',
                '1001',
                'team_only; no_org_manage; no_crm_import; no_privacy_export',
                implode('; ', $this->access->rolePermissions('team_leader')),
                'Team Leader for Inbound Desk',
            ],
            [
                'Bengaluru Hub',
                'Bengaluru, India',
                'South India customer operations and inbound desk',
                '40',
                'mira.iyer@company.test',
                'Customer Intake',
                'Handles first-response enquiries and qualification',
                'arjun.nair@company.test',
                'Inbound Desk',
                'Answers incoming calls and qualifies new leads',
                '15',
                'arjun.nair@company.test',
                'Neha Menon',
                'neha.menon@company.test',
                'employee',
                '+918047286303',
                '1002',
                'own_work_only; no_team_assign; no_crm_import',
                implode('; ', $this->access->rolePermissions('employee')),
                'Inbound Desk specialist',
            ],
            [
                'Pune Hub',
                'Pune, India',
                'West India follow-up and retention hub',
                '30',
                'kabir.shah@company.test',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                'Kabir Shah',
                'kabir.shah@company.test',
                'branch_admin',
                '+912047286401',
                '',
                'branch_only; mfa_required; no_governance; no_branch_create',
                implode('; ', $this->access->rolePermissions('branch_admin')),
                'Branch Admin for Pune Hub',
            ],
            [
                'Pune Hub',
                'Pune, India',
                'West India follow-up and retention hub',
                '30',
                'kabir.shah@company.test',
                'Retention',
                'Follows up on active customer accounts',
                'kabir.shah@company.test',
                'Follow-Up Team',
                'Handles scheduled callbacks and renewals',
                '12',
                'sana.khan@company.test',
                'Sana Khan',
                'sana.khan@company.test',
                'team_leader',
                'sip:sana@company.test',
                '1003',
                'team_only; no_org_manage; no_crm_import',
                implode('; ', $this->access->rolePermissions('team_leader')),
                'Team Leader for Follow-Up Team',
            ],
            [
                'Pune Hub',
                'Pune, India',
                'West India follow-up and retention hub',
                '30',
                'kabir.shah@company.test',
                'Retention',
                'Follows up on active customer accounts',
                'kabir.shah@company.test',
                'Follow-Up Team',
                'Handles scheduled callbacks and renewals',
                '12',
                'sana.khan@company.test',
                'Rohan Das',
                'rohan.das@company.test',
                'employee',
                '+912047286402',
                '1004',
                'own_work_only; deny:telephony.manual_dial',
                implode('; ', array_values(array_diff($this->access->rolePermissions('employee'), ['telephony.manual_dial']))),
                'Example member with manual dial restricted',
            ],
        ];
    }

    private function referenceRows(): array
    {
        return [
            ['role', 'scope_requirement', 'mfa_required', 'default_restrictions', 'allowed_access_points'],
            ['super_admin', 'Organization-wide (leave branch, department, team blank)', 'Yes', 'None within organization', implode('; ', $this->access->rolePermissions('super_admin'))],
            ['branch_admin', 'One branch (branch required, leave team blank)', 'Yes', 'Branch-scoped; cannot create branches, manage Super Admins, or view audit log', implode('; ', $this->access->rolePermissions('branch_admin'))],
            ['team_leader', 'One branch + one team (both required)', 'No', 'Team-scoped; no org, branch, workforce, CRM import, or privacy management', implode('; ', $this->access->rolePermissions('team_leader'))],
            ['employee', 'One branch + one team (both required)', 'No', 'Own work only; no structure, assignment, or admin controls', implode('; ', $this->access->rolePermissions('employee'))],
        ];
    }

    private function buildTemplateXlsx(array $setupRows, array $referenceRows): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'org_tpl_');
        if ($temp === false) {
            throw new RuntimeException('Unable to allocate temporary file for spreadsheet template.');
        }
        $zip = new ZipArchive;
        if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($temp);
            throw new RuntimeException('Unable to create XLSX archive.');
        }

        try {
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'</Types>');

            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>');

            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets>'
                .'<sheet name="Organization Setup" sheetId="1" r:id="rId1"/>'
                .'<sheet name="Role &amp; Access Reference" sheetId="2" r:id="rId2"/>'
                .'</sheets>'
                .'</workbook>');

            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
                .'</Relationships>');

            $zip->addFromString('xl/worksheets/sheet1.xml', $this->worksheetXml($setupRows));
            $zip->addFromString('xl/worksheets/sheet2.xml', $this->worksheetXml($referenceRows));
            $zip->close();

            return (string) file_get_contents($temp);
        } finally {
            @unlink($temp);
        }
    }

    private function worksheetXml(array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        foreach ($rows as $rowIndex => $cells) {
            $rowNumber = $rowIndex + 1;
            $xml .= '<row r="'.$rowNumber.'">';
            foreach ($cells as $colIndex => $value) {
                $ref = $this->columnLetters($colIndex).$rowNumber;
                $escaped = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= '<c r="'.$ref.'" t="inlineStr"><is><t>'.$escaped.'</t></is></c>';
            }
            $xml .= '</row>';
        }

        return $xml.'</sheetData></worksheet>';
    }

    private function columnLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letters = chr(65 + $mod).$letters;
            $num = intdiv($num - 1, 26);
        }

        return $letters;
    }
}
