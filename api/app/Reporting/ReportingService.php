<?php

namespace App\Reporting;

use App\Identity\WorkforceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class ReportingService
{
    public const DASHBOARD_TYPES = ['branch', 'team', 'employee', 'campaign', 'source'];

    public function __construct(private WorkforceAccess $access) {}

    /**
     * @return array<string, mixed>
     */
    public function filterOptions(stdClass $actor): array
    {
        $this->access->authorize($actor, 'crm.read');

        $branches = $this->access->branches($actor)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (stdClass $row): array => ['id' => $row->id, 'name' => $row->name])
            ->all();

        $departments = $this->access->departments($actor)
            ->orderBy('name')
            ->get(['id', 'branch_id', 'name'])
            ->map(fn (stdClass $row): array => ['id' => $row->id, 'branch_id' => $row->branch_id, 'name' => $row->name])
            ->all();

        $teams = $this->access->teams($actor)
            ->orderBy('name')
            ->get(['id', 'branch_id', 'department_id', 'name'])
            ->map(fn (stdClass $row): array => [
                'id' => $row->id,
                'branch_id' => $row->branch_id,
                'department_id' => $row->department_id,
                'name' => $row->name,
            ])
            ->all();

        $employees = $this->access->directory(
            DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id'),
            $actor,
        )
            ->orderBy('users.name')
            ->get(['employees.id', 'users.name', 'employees.role', 'employees.branch_id', 'employees.team_id'])
            ->map(fn (stdClass $row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'role' => $row->role,
                'branch_id' => $row->branch_id,
                'team_id' => $row->team_id,
            ])
            ->all();

        $catalogQuery = DB::table('crm_catalog')
            ->where('organization_id', $actor->organization_id)
            ->where(function ($q) use ($actor): void {
                $q->whereNull('branch_id');
                if ($actor->branch_id !== null) {
                    $q->orWhere('branch_id', $actor->branch_id);
                }
            })
            ->orderBy('label')
            ->get(['id', 'kind', 'label', 'branch_id', 'archived']);

        return [
            'timezone' => DB::table('organizations')->where('id', $actor->organization_id)->value('timezone') ?: 'UTC',
            'branches' => $branches,
            'departments' => $departments,
            'teams' => $teams,
            'employees' => $employees,
            'campaigns' => $catalogQuery->where('kind', 'campaign')->values()->map(fn (stdClass $r): array => ['id' => $r->id, 'label' => $r->label, 'branch_id' => $r->branch_id])->all(),
            'sources' => $catalogQuery->where('kind', 'source')->values()->map(fn (stdClass $r): array => ['id' => $r->id, 'label' => $r->label, 'branch_id' => $r->branch_id])->all(),
            'stages' => $catalogQuery->where('kind', 'stage')->values()->map(fn (stdClass $r): array => ['id' => $r->id, 'label' => $r->label])->all(),
            'dispositions' => $catalogQuery->where('kind', 'disposition')->values()->map(fn (stdClass $r): array => ['id' => $r->id, 'label' => $r->label])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function dashboard(stdClass $actor, string $type, array $input): array
    {
        $this->authorizeDashboard($actor, $type);
        $filter = ReportFilter::fromInput($actor, $input);

        $dataset = $this->collectFilteredDataset($filter);

        $summary = $this->computeSummary($dataset, $filter);
        $series = $this->computeSeries($dataset, $filter);
        $rows = $this->computeBreakdown($dataset, $type, $filter);

        $totalRows = count($rows);
        $offset = ($filter->page - 1) * $filter->perPage;
        $pagedRows = array_slice($rows, $offset, $filter->perPage);

        return [
            'dashboard_type' => $type,
            'filters' => $filter->toArray(),
            'summary' => $summary,
            'series' => $series,
            'rows' => $pagedRows,
            'meta' => [
                'page' => $filter->page,
                'per_page' => $filter->perPage,
                'total' => $totalRows,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function drillDown(stdClass $actor, string $entity, array $input): array
    {
        $this->access->authorize($actor, 'crm.read');
        $filter = ReportFilter::fromInput($actor, $input);
        $dataset = $this->collectFilteredDataset($filter);

        $items = match ($entity) {
            'calls' => $dataset['calls']->map(fn (stdClass $c): array => [
                'id' => $c->id,
                'direction' => $c->direction,
                'state' => $c->state,
                'terminal_outcome' => $c->terminal_outcome,
                'branch_id' => $c->branch_id,
                'branch_name' => $c->branch_name,
                'team_id' => $c->team_id,
                'team_name' => $c->team_name,
                'employee_id' => $c->employee_id,
                'employee_name' => $c->employee_name,
                'lead_id' => $c->lead_id,
                'lead_title' => $c->lead_title,
                'duration_seconds' => $c->duration_seconds === null ? null : (int) $c->duration_seconds,
                'customer_duration_seconds' => $c->customer_duration_seconds === null ? null : (int) $c->customer_duration_seconds,
                'disposition_status' => $c->disposition_status,
                'disposition_label' => $c->outcome_label,
                'requested_at' => CarbonImmutable::parse($c->requested_at, 'UTC')->toIso8601String(),
            ])->values()->all(),
            'leads' => $dataset['leads']->map(function (stdClass $l) use ($dataset): array {
                $attr = $dataset['lead_attr'][$l->id] ?? [];

                return [
                    'id' => $l->id,
                    'title' => $l->title,
                    'contact_name' => $l->contact_name,
                    'branch_id' => $l->branch_id,
                    'branch_name' => $l->branch_name,
                    'team_id' => $l->team_id,
                    'owner_id' => $l->owner_id,
                    'owner_name' => $l->owner_name,
                    'stage_label' => $attr['stage_label'] ?? null,
                    'campaign_label' => $attr['campaign_label'] ?? null,
                    'source_label' => $attr['source_label'] ?? null,
                    'converted' => $attr['converted'] ?? false,
                    'created_at' => CarbonImmutable::parse($l->created_at, 'UTC')->toIso8601String(),
                ];
            })->values()->all(),
            'tasks' => $dataset['tasks']->map(fn (stdClass $t): array => [
                'id' => $t->id,
                'kind' => $t->kind,
                'title' => $t->title,
                'status' => $t->status,
                'branch_id' => $t->branch_id,
                'team_id' => $t->team_id,
                'assigned_employee_id' => $t->assigned_employee_id,
                'assigned_employee_name' => $t->assigned_employee_name,
                'lead_id' => $t->lead_id,
                'due_at' => CarbonImmutable::parse($t->due_at, 'UTC')->toIso8601String(),
                'completed_at' => $t->completed_at ? CarbonImmutable::parse($t->completed_at, 'UTC')->toIso8601String() : null,
            ])->values()->all(),
            'dispositions' => $dataset['dispositions']->map(fn (stdClass $d): array => [
                'id' => $d->id,
                'call_session_id' => $d->call_session_id,
                'status' => $d->status,
                'technical_outcome' => $d->technical_outcome,
                'outcome_label' => $d->outcome_label,
                'branch_id' => $d->branch_id,
                'team_id' => $d->team_id,
                'accountable_employee_id' => $d->accountable_employee_id,
                'accountable_employee_name' => $d->accountable_employee_name,
                'created_at' => CarbonImmutable::parse($d->created_at, 'UTC')->toIso8601String(),
                'resolved_at' => $d->resolved_at ? CarbonImmutable::parse($d->resolved_at, 'UTC')->toIso8601String() : null,
            ])->values()->all(),
            default => abort(404),
        };

        $total = count($items);
        $offset = ($filter->page - 1) * $filter->perPage;

        return [
            'entity' => $entity,
            'data' => array_slice($items, $offset, $filter->perPage),
            'meta' => [
                'page' => $filter->page,
                'per_page' => $filter->perPage,
                'total' => $total,
            ],
        ];
    }

    /**
     * Collects all rows for export so dashboard, drill-down, and exports share exact calculations.
     *
     * @return list<array<string, mixed>>
     */
    public function exportRows(stdClass $actor, string $type, ReportFilter $filter): array
    {
        $this->authorizeDashboard($actor, $type);
        $dataset = $this->collectFilteredDataset($filter);

        return $this->computeBreakdown($dataset, $type, $filter);
    }

    public function authorizeDashboard(stdClass $actor, string $type): void
    {
        if (! in_array($type, self::DASHBOARD_TYPES, true)) {
            abort(404, 'Unknown reporting dashboard.');
        }

        if (in_array($type, ['branch', 'team'], true)) {
            $this->access->authorize($actor, 'structure.read');
        } else {
            $this->access->authorize($actor, 'crm.read');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function collectFilteredDataset(ReportFilter $filter): array
    {
        $startStr = $filter->startUtc->format('Y-m-d H:i:s.u');
        $endStr = $filter->endUtc->format('Y-m-d H:i:s.u');

        $departmentTeamIds = null;
        if ($filter->departmentId !== null) {
            $departmentTeamIds = DB::table('teams')
                ->where('department_id', $filter->departmentId)
                ->pluck('id')
                ->all();
        }

        $leadsQuery = DB::table('crm_leads')
            ->join('crm_contacts', 'crm_contacts.id', '=', 'crm_leads.contact_id')
            ->join('branches', 'branches.id', '=', 'crm_contacts.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'crm_leads.team_id')
            ->where('branches.organization_id', $filter->organizationId)
            ->when($filter->branchId !== null, fn ($q) => $q->where('crm_contacts.branch_id', $filter->branchId))
            ->when($departmentTeamIds !== null, fn ($q) => $q->whereIn('crm_leads.team_id', $departmentTeamIds))
            ->when($filter->teamId !== null, fn ($q) => $q->where('crm_leads.team_id', $filter->teamId))
            ->when($filter->employeeId !== null, fn ($q) => $q->where('crm_leads.owner_id', $filter->employeeId));

        $allScopedLeads = $leadsQuery->get([
            'crm_leads.id',
            'crm_leads.title',
            'crm_leads.contact_id',
            'crm_leads.team_id',
            'crm_leads.owner_id',
            'crm_leads.owner_name',
            'crm_leads.attribution',
            'crm_leads.created_at',
            'crm_contacts.name as contact_name',
            'crm_contacts.branch_id',
            'branches.name as branch_name',
            'teams.name as team_name',
        ]);

        $leadAttr = [];
        $filteredLeads = collect();
        $matchingLeadIdsByCatalog = [];
        $hasLeadCatalogFilter = $filter->campaignId !== null || $filter->sourceId !== null || $filter->stageId !== null;

        foreach ($allScopedLeads as $lead) {
            $parsed = $this->parseAttribution($lead->attribution);
            $leadAttr[$lead->id] = $parsed;

            if ($filter->campaignId !== null && ($parsed['campaign_id'] ?? null) !== $filter->campaignId) {
                continue;
            }
            if ($filter->sourceId !== null && ($parsed['source_id'] ?? null) !== $filter->sourceId) {
                continue;
            }
            if ($filter->stageId !== null && ($parsed['stage_id'] ?? null) !== $filter->stageId) {
                continue;
            }

            $matchingLeadIdsByCatalog[$lead->id] = true;
            $filteredLeads->push($lead);
        }

        // Conversion events within the reporting period (handles late conversions accurately).
        $conversionEvents = collect();
        if ($filteredLeads->isNotEmpty()) {
            $leadIds = $filteredLeads->pluck('id')->all();
            foreach (array_chunk($leadIds, 500) as $chunk) {
                $events = DB::table('crm_lead_events')
                    ->whereIn('lead_id', $chunk)
                    ->where('occurred_at', '>=', $startStr)
                    ->where('occurred_at', '<', $endStr)
                    ->whereIn('kind', ['lead.attribution_changed', 'lead.updated', 'lead.created', 'lead.imported'])
                    ->orderBy('occurred_at')
                    ->get(['lead_id', 'kind', 'attribution', 'occurred_at']);
                $conversionEvents = $conversionEvents->concat($events);
            }
        }

        $convertedLeadsInPeriod = collect();
        $convertedLeadIdsSeen = [];
        foreach ($conversionEvents as $event) {
            $attr = $this->parseAttribution($event->attribution);
            if (($attr['converted'] ?? false) && ! isset($convertedLeadIdsSeen[$event->lead_id])) {
                $convertedLeadIdsSeen[$event->lead_id] = true;
                $convertedLeadsInPeriod->push([
                    'lead_id' => $event->lead_id,
                    'occurred_at' => $event->occurred_at,
                ]);
            }
        }
        // Fallback if lead attribution shows converted in period without explicit event attribution payload
        foreach ($filteredLeads as $lead) {
            if (($leadAttr[$lead->id]['converted'] ?? false) && ! isset($convertedLeadIdsSeen[$lead->id])) {
                if ($lead->created_at >= $startStr && $lead->created_at < $endStr) {
                    $convertedLeadIdsSeen[$lead->id] = true;
                    $convertedLeadsInPeriod->push([
                        'lead_id' => $lead->id,
                        'occurred_at' => $lead->created_at,
                    ]);
                }
            }
        }

        $leadsCreatedInPeriod = $filteredLeads->filter(
            fn (stdClass $l): bool => $l->created_at >= $startStr && $l->created_at < $endStr
        )->values();

        // Calls in period: snapshot attribution on call_sessions preserves branch/team/employee history across moves.
        $calls = DB::table('call_sessions')
            ->leftJoin('branches', 'branches.id', '=', 'call_sessions.branch_id')
            ->leftJoin('teams', 'teams.id', '=', 'call_sessions.team_id')
            ->leftJoin('employees', 'employees.id', '=', 'call_sessions.employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('crm_leads', 'crm_leads.id', '=', 'call_sessions.lead_id')
            ->leftJoin('call_dispositions', 'call_dispositions.call_session_id', '=', 'call_sessions.id')
            ->where('call_sessions.organization_id', $filter->organizationId)
            ->where('call_sessions.requested_at', '>=', $startStr)
            ->where('call_sessions.requested_at', '<', $endStr)
            ->when($filter->branchId !== null, fn ($q) => $q->where('call_sessions.branch_id', $filter->branchId))
            ->when($departmentTeamIds !== null, fn ($q) => $q->whereIn('call_sessions.team_id', $departmentTeamIds))
            ->when($filter->teamId !== null, fn ($q) => $q->where('call_sessions.team_id', $filter->teamId))
            ->when($filter->employeeId !== null, fn ($q) => $q->where('call_sessions.employee_id', $filter->employeeId))
            ->when($filter->direction !== null, fn ($q) => $q->where('call_sessions.direction', $filter->direction))
            ->when($filter->callStatus !== null, function ($q) use ($filter): void {
                if (in_array($filter->callStatus, ['requested', 'ringing', 'connected', 'terminal'], true)) {
                    $q->where('call_sessions.state', $filter->callStatus);
                } else {
                    $q->where('call_sessions.terminal_outcome', $filter->callStatus);
                }
            })
            ->when($filter->dispositionId !== null, fn ($q) => $q->where('call_dispositions.catalog_item_id', $filter->dispositionId))
            ->orderByDesc('call_sessions.requested_at')
            ->get([
                'call_sessions.id',
                'call_sessions.branch_id',
                'call_sessions.team_id',
                'call_sessions.employee_id',
                'call_sessions.lead_id',
                'call_sessions.direction',
                'call_sessions.state',
                'call_sessions.terminal_outcome',
                'call_sessions.duration_seconds',
                'call_sessions.customer_duration_seconds',
                'call_sessions.requested_at',
                'call_sessions.connected_at',
                'call_sessions.ended_at',
                'branches.name as branch_name',
                'teams.name as team_name',
                'users.name as employee_name',
                'crm_leads.title as lead_title',
                'crm_leads.attribution as lead_attribution',
                'call_dispositions.id as disposition_id',
                'call_dispositions.status as disposition_status',
                'call_dispositions.catalog_item_id as disposition_catalog_item_id',
                'call_dispositions.outcome_label',
            ]);

        if ($hasLeadCatalogFilter) {
            $calls = $calls->filter(function (stdClass $call) use ($matchingLeadIdsByCatalog, $leadAttr, $filter): bool {
                if ($call->lead_id === null) {
                    return false;
                }
                if (isset($matchingLeadIdsByCatalog[$call->lead_id])) {
                    return true;
                }
                $attr = $leadAttr[$call->lead_id] ?? $this->parseAttribution($call->lead_attribution);

                return ($filter->campaignId === null || ($attr['campaign_id'] ?? null) === $filter->campaignId)
                    && ($filter->sourceId === null || ($attr['source_id'] ?? null) === $filter->sourceId)
                    && ($filter->stageId === null || ($attr['stage_id'] ?? null) === $filter->stageId);
            })->values();
        }

        // Dispositions in period
        $dispositions = DB::table('call_dispositions')
            ->join('call_sessions', 'call_sessions.id', '=', 'call_dispositions.call_session_id')
            ->leftJoin('employees', 'employees.id', '=', 'call_dispositions.accountable_employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('crm_leads', 'crm_leads.id', '=', 'call_sessions.lead_id')
            ->where('call_dispositions.organization_id', $filter->organizationId)
            ->where('call_dispositions.created_at', '>=', $startStr)
            ->where('call_dispositions.created_at', '<', $endStr)
            ->when($filter->branchId !== null, fn ($q) => $q->where('call_dispositions.branch_id', $filter->branchId))
            ->when($departmentTeamIds !== null, fn ($q) => $q->whereIn('call_dispositions.team_id', $departmentTeamIds))
            ->when($filter->teamId !== null, fn ($q) => $q->where('call_dispositions.team_id', $filter->teamId))
            ->when($filter->employeeId !== null, fn ($q) => $q->where('call_dispositions.accountable_employee_id', $filter->employeeId))
            ->when($filter->direction !== null, fn ($q) => $q->where('call_sessions.direction', $filter->direction))
            ->when($filter->dispositionId !== null, fn ($q) => $q->where('call_dispositions.catalog_item_id', $filter->dispositionId))
            ->orderByDesc('call_dispositions.created_at')
            ->get([
                'call_dispositions.*',
                'users.name as accountable_employee_name',
                'crm_leads.attribution as lead_attribution',
                'call_sessions.lead_id',
            ]);

        if ($hasLeadCatalogFilter) {
            $dispositions = $dispositions->filter(function (stdClass $d) use ($matchingLeadIdsByCatalog, $leadAttr, $filter): bool {
                if ($d->lead_id === null) {
                    return false;
                }
                if (isset($matchingLeadIdsByCatalog[$d->lead_id])) {
                    return true;
                }
                $attr = $leadAttr[$d->lead_id] ?? $this->parseAttribution($d->lead_attribution);

                return ($filter->campaignId === null || ($attr['campaign_id'] ?? null) === $filter->campaignId)
                    && ($filter->sourceId === null || ($attr['source_id'] ?? null) === $filter->sourceId)
                    && ($filter->stageId === null || ($attr['stage_id'] ?? null) === $filter->stageId);
            })->values();
        }

        // Tasks due/created in period
        $tasks = DB::table('tasks')
            ->leftJoin('employees', 'employees.id', '=', 'tasks.assigned_employee_id')
            ->leftJoin('users', 'users.id', '=', 'employees.user_id')
            ->leftJoin('crm_leads', 'crm_leads.id', '=', 'tasks.lead_id')
            ->where('tasks.organization_id', $filter->organizationId)
            ->where('tasks.due_at', '>=', $startStr)
            ->where('tasks.due_at', '<', $endStr)
            ->when($filter->branchId !== null, fn ($q) => $q->where('tasks.branch_id', $filter->branchId))
            ->when($departmentTeamIds !== null, fn ($q) => $q->whereIn('tasks.team_id', $departmentTeamIds))
            ->when($filter->teamId !== null, fn ($q) => $q->where('tasks.team_id', $filter->teamId))
            ->when($filter->employeeId !== null, fn ($q) => $q->where('tasks.assigned_employee_id', $filter->employeeId))
            ->orderByDesc('tasks.due_at')
            ->get([
                'tasks.*',
                'users.name as assigned_employee_name',
                'crm_leads.attribution as lead_attribution',
            ]);

        if ($hasLeadCatalogFilter) {
            $tasks = $tasks->filter(function (stdClass $t) use ($matchingLeadIdsByCatalog, $leadAttr, $filter): bool {
                if ($t->lead_id === null) {
                    return false;
                }
                if (isset($matchingLeadIdsByCatalog[$t->lead_id])) {
                    return true;
                }
                $attr = $leadAttr[$t->lead_id] ?? $this->parseAttribution($t->lead_attribution);

                return ($filter->campaignId === null || ($attr['campaign_id'] ?? null) === $filter->campaignId)
                    && ($filter->sourceId === null || ($attr['source_id'] ?? null) === $filter->sourceId)
                    && ($filter->stageId === null || ($attr['stage_id'] ?? null) === $filter->stageId);
            })->values();
        }

        // First response times for leads created in period
        $firstCallByLead = [];
        if ($leadsCreatedInPeriod->isNotEmpty()) {
            $createdIds = $leadsCreatedInPeriod->pluck('id')->all();
            foreach (array_chunk($createdIds, 500) as $chunk) {
                $rows = DB::table('call_sessions')
                    ->whereIn('lead_id', $chunk)
                    ->select('lead_id', DB::raw('MIN(requested_at) as first_requested_at'))
                    ->groupBy('lead_id')
                    ->get();
                foreach ($rows as $r) {
                    $firstCallByLead[$r->lead_id] = $r->first_requested_at;
                }
            }
        }

        return [
            'calls' => $calls,
            'leads' => $leadsCreatedInPeriod,
            'all_open_leads' => $filteredLeads->filter(fn (stdClass $l): bool => ! ($leadAttr[$l->id]['converted'] ?? false))->values(),
            'all_leads_by_id' => $filteredLeads->keyBy('id'),
            'lead_attr' => $leadAttr,
            'conversions' => $convertedLeadsInPeriod,
            'dispositions' => $dispositions,
            'tasks' => $tasks,
            'first_call_by_lead' => $firstCallByLead,
        ];
    }

    /**
     * @param  array<string, mixed>  $dataset
     * @return array<string, mixed>
     */
    public function computeSummary(array $dataset, ReportFilter $filter): array
    {
        /** @var Collection<int, stdClass> $calls */
        $calls = $dataset['calls'];
        /** @var Collection<int, stdClass> $leads */
        $leads = $dataset['leads'];
        /** @var Collection<int, array{lead_id: string, occurred_at: string}> $conversions */
        $conversions = $dataset['conversions'];
        /** @var Collection<int, stdClass> $dispositions */
        $dispositions = $dataset['dispositions'];
        /** @var Collection<int, stdClass> $tasks */
        $tasks = $dataset['tasks'];
        /** @var Collection<int, stdClass> $openLeads */
        $openLeads = $dataset['all_open_leads'];
        $firstCalls = $dataset['first_call_by_lead'];

        $callCount = $calls->count();
        $answeredCalls = $calls->filter(fn (stdClass $c): bool => $c->connected_at !== null || $c->terminal_outcome === 'completed');
        $answeredCount = $answeredCalls->count();
        $missedCount = $calls->filter(fn (stdClass $c): bool => in_array($c->terminal_outcome, ['missed', 'no_answer'], true))->count();

        $talkSamples = $answeredCalls
            ->map(fn (stdClass $c): ?int => $c->customer_duration_seconds !== null ? (int) $c->customer_duration_seconds : ($c->duration_seconds !== null ? (int) $c->duration_seconds : null))
            ->filter(fn (?int $v): bool => $v !== null)
            ->values();
        $totalTalkSeconds = $talkSamples->sum();
        $avgTalkSeconds = $talkSamples->isNotEmpty() ? round($totalTalkSeconds / $talkSamples->count(), 1) : 0.0;

        $leadsCreated = $leads->count();
        $leadConversions = $conversions->count();
        $conversionRate = $leadsCreated > 0 ? round(($leadConversions / $leadsCreated) * 100, 2) : 0.0;

        $tasksTotal = $tasks->count();
        $tasksCompleted = $tasks->where('status', 'completed')->count();
        $followUpRate = $tasksTotal > 0 ? round(($tasksCompleted / $tasksTotal) * 100, 2) : 0.0;

        $dispTotal = $dispositions->count();
        $dispCompleted = $dispositions->where('status', 'completed')->count();
        $dispRate = $dispTotal > 0 ? round(($dispCompleted / $dispTotal) * 100, 2) : 0.0;

        $frtSeconds = [];
        foreach ($leads as $lead) {
            if (! isset($firstCalls[$lead->id])) {
                continue;
            }
            $leadAt = CarbonImmutable::parse($lead->created_at, 'UTC');
            $callAt = CarbonImmutable::parse($firstCalls[$lead->id], 'UTC');
            $diff = max(0, $leadAt->diffInSeconds($callAt, false));
            $frtSeconds[] = $diff;
        }
        $avgFrtSeconds = $frtSeconds !== [] ? round(array_sum($frtSeconds) / count($frtSeconds), 1) : null;

        $asOf = CarbonImmutable::now('UTC')->lt($filter->endUtc) ? CarbonImmutable::now('UTC') : $filter->endUtc;
        $ageHours = [];
        $buckets = ['under_24h' => 0, 'days_1_to_3' => 0, 'days_3_to_7' => 0, 'over_7d' => 0];
        foreach ($openLeads as $lead) {
            $created = CarbonImmutable::parse($lead->created_at, 'UTC');
            if ($created->greaterThan($asOf)) {
                continue;
            }
            $hours = $created->diffInMinutes($asOf) / 60;
            $ageHours[] = $hours;
            if ($hours < 24) {
                $buckets['under_24h']++;
            } elseif ($hours < 72) {
                $buckets['days_1_to_3']++;
            } elseif ($hours < 168) {
                $buckets['days_3_to_7']++;
            } else {
                $buckets['over_7d']++;
            }
        }

        $activeEmployees = $calls->pluck('employee_id')->filter()->unique()->count();
        $productivityScore = $callCount + $dispCompleted + $tasksCompleted;

        return [
            'call_count' => $callCount,
            'answered_calls' => $answeredCount,
            'answer_rate' => $callCount > 0 ? round(($answeredCount / $callCount) * 100, 2) : 0.0,
            'missed_calls' => $missedCount,
            'missed_call_rate' => $callCount > 0 ? round(($missedCount / $callCount) * 100, 2) : 0.0,
            'total_talk_seconds' => $totalTalkSeconds,
            'average_talk_time_seconds' => $avgTalkSeconds,
            'leads_created' => $leadsCreated,
            'lead_conversions' => $leadConversions,
            'conversion_rate' => $conversionRate,
            'tasks_total' => $tasksTotal,
            'tasks_completed' => $tasksCompleted,
            'follow_up_completion_rate' => $followUpRate,
            'dispositions_total' => $dispTotal,
            'dispositions_completed' => $dispCompleted,
            'disposition_completion_rate' => $dispRate,
            'first_response_time_seconds' => $avgFrtSeconds,
            'productivity' => [
                'actions_completed' => $productivityScore,
                'active_agents' => $activeEmployees,
                'calls_per_agent' => $activeEmployees > 0 ? round($callCount / $activeEmployees, 2) : 0.0,
            ],
            'lead_ageing' => [
                'open_leads' => count($ageHours),
                'average_age_hours' => $ageHours !== [] ? round(array_sum($ageHours) / count($ageHours), 1) : 0.0,
                'buckets' => $buckets,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $dataset
     * @return list<array<string, mixed>>
     */
    private function computeSeries(array $dataset, ReportFilter $filter): array
    {
        $buckets = [];
        $cursor = CarbonImmutable::parse($filter->fromDate, $filter->timezone)->startOfDay();
        $end = CarbonImmutable::parse($filter->toDate, $filter->timezone)->addDay()->startOfDay();

        while ($cursor->lt($end)) {
            $key = $filter->granularity === 'hourly'
                ? $cursor->format('Y-m-d H:00')
                : $cursor->toDateString();
            $buckets[$key] = [
                'bucket' => $key,
                'call_count' => 0,
                'answered_calls' => 0,
                'missed_calls' => 0,
                'leads_created' => 0,
                'lead_conversions' => 0,
                'tasks_completed' => 0,
            ];
            $cursor = $filter->granularity === 'hourly' ? $cursor->addHour() : $cursor->addDay();
        }

        $bucketKey = function (string $utcTimestamp) use ($filter): string {
            $local = CarbonImmutable::parse($utcTimestamp, 'UTC')->setTimezone($filter->timezone);

            return $filter->granularity === 'hourly' ? $local->format('Y-m-d H:00') : $local->toDateString();
        };

        foreach ($dataset['calls'] as $call) {
            $k = $bucketKey($call->requested_at);
            if (! isset($buckets[$k])) {
                continue;
            }
            $buckets[$k]['call_count']++;
            if ($call->connected_at !== null || $call->terminal_outcome === 'completed') {
                $buckets[$k]['answered_calls']++;
            }
            if (in_array($call->terminal_outcome, ['missed', 'no_answer'], true)) {
                $buckets[$k]['missed_calls']++;
            }
        }
        foreach ($dataset['leads'] as $lead) {
            $k = $bucketKey($lead->created_at);
            if (isset($buckets[$k])) {
                $buckets[$k]['leads_created']++;
            }
        }
        foreach ($dataset['conversions'] as $conv) {
            $k = $bucketKey($conv['occurred_at']);
            if (isset($buckets[$k])) {
                $buckets[$k]['lead_conversions']++;
            }
        }
        foreach ($dataset['tasks'] as $task) {
            if ($task->status === 'completed' && $task->completed_at !== null) {
                $k = $bucketKey($task->completed_at);
                if (isset($buckets[$k])) {
                    $buckets[$k]['tasks_completed']++;
                }
            }
        }

        return array_values($buckets);
    }

    /**
     * @param  array<string, mixed>  $dataset
     * @return list<array<string, mixed>>
     */
    private function computeBreakdown(array $dataset, string $type, ReportFilter $filter): array
    {
        $groups = [];
        $allLeadsById = $dataset['all_leads_by_id'];
        $leadAttr = $dataset['lead_attr'];

        $dimForLead = function (?stdClass $lead, ?string $fallbackId, ?string $fallbackName) use ($type, $leadAttr): array {
            if ($type === 'campaign') {
                $id = $lead ? ($leadAttr[$lead->id]['campaign_id'] ?? 'unassigned') : 'unassigned';
                $label = $lead ? ($leadAttr[$lead->id]['campaign_label'] ?? 'No campaign') : 'No campaign';

                return [$id, $label];
            }
            if ($type === 'source') {
                $id = $lead ? ($leadAttr[$lead->id]['source_id'] ?? 'unassigned') : 'unassigned';
                $label = $lead ? ($leadAttr[$lead->id]['source_label'] ?? 'No source') : 'No source';

                return [$id, $label];
            }

            return [$fallbackId ?: 'unassigned', $fallbackName ?: 'Unassigned'];
        };

        $ensure = function (string $key, string $label) use (&$groups): void {
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'dimension_id' => $key,
                    'dimension_label' => $label,
                    'call_count' => 0,
                    'answered_calls' => 0,
                    'missed_calls' => 0,
                    'talk_seconds' => 0,
                    'talk_samples' => 0,
                    'leads_created' => 0,
                    'lead_conversions' => 0,
                    'tasks_total' => 0,
                    'tasks_completed' => 0,
                    'dispositions_total' => 0,
                    'dispositions_completed' => 0,
                    'frt_sum' => 0,
                    'frt_count' => 0,
                ];
            }
        };

        foreach ($dataset['calls'] as $c) {
            $lead = $c->lead_id ? $allLeadsById->get($c->lead_id) : null;
            [$id, $label] = match ($type) {
                'branch' => [$c->branch_id ?: 'unassigned', $c->branch_name ?: 'Unassigned'],
                'team' => [$c->team_id ?: 'unassigned', $c->team_name ?: 'Unassigned'],
                'employee' => [$c->employee_id ?: 'unassigned', $c->employee_name ?: 'Unassigned'],
                default => $dimForLead($lead, null, null),
            };
            $ensure($id, $label);
            $groups[$id]['call_count']++;
            if ($c->connected_at !== null || $c->terminal_outcome === 'completed') {
                $groups[$id]['answered_calls']++;
                $dur = $c->customer_duration_seconds ?? $c->duration_seconds;
                if ($dur !== null) {
                    $groups[$id]['talk_seconds'] += (int) $dur;
                    $groups[$id]['talk_samples']++;
                }
            }
            if (in_array($c->terminal_outcome, ['missed', 'no_answer'], true)) {
                $groups[$id]['missed_calls']++;
            }
        }

        $firstCalls = $dataset['first_call_by_lead'];
        foreach ($dataset['leads'] as $l) {
            [$id, $label] = match ($type) {
                'branch' => [$l->branch_id ?: 'unassigned', $l->branch_name ?: 'Unassigned'],
                'team' => [$l->team_id ?: 'unassigned', $l->team_name ?: 'Unassigned'],
                'employee' => [$l->owner_id ?: 'unassigned', $l->owner_name ?: 'Unassigned'],
                default => $dimForLead($l, null, null),
            };
            $ensure($id, $label);
            $groups[$id]['leads_created']++;
            if (isset($firstCalls[$l->id])) {
                $groups[$id]['frt_sum'] += max(0, CarbonImmutable::parse($l->created_at, 'UTC')->diffInSeconds(CarbonImmutable::parse($firstCalls[$l->id], 'UTC'), false));
                $groups[$id]['frt_count']++;
            }
        }

        foreach ($dataset['conversions'] as $conv) {
            $l = $allLeadsById->get($conv['lead_id']);
            if (! $l) {
                continue;
            }
            [$id, $label] = match ($type) {
                'branch' => [$l->branch_id ?: 'unassigned', $l->branch_name ?: 'Unassigned'],
                'team' => [$l->team_id ?: 'unassigned', $l->team_name ?: 'Unassigned'],
                'employee' => [$l->owner_id ?: 'unassigned', $l->owner_name ?: 'Unassigned'],
                default => $dimForLead($l, null, null),
            };
            $ensure($id, $label);
            $groups[$id]['lead_conversions']++;
        }

        foreach ($dataset['tasks'] as $t) {
            $l = $t->lead_id ? $allLeadsById->get($t->lead_id) : null;
            [$id, $label] = match ($type) {
                'branch' => [$t->branch_id ?: 'unassigned', $t->branch_id ?: 'Unassigned'],
                'team' => [$t->team_id ?: 'unassigned', $t->team_id ?: 'Unassigned'],
                'employee' => [$t->assigned_employee_id ?: 'unassigned', $t->assigned_employee_name ?: 'Unassigned'],
                default => $dimForLead($l, null, null),
            };
            $ensure($id, $label);
            $groups[$id]['tasks_total']++;
            if ($t->status === 'completed') {
                $groups[$id]['tasks_completed']++;
            }
        }

        foreach ($dataset['dispositions'] as $d) {
            $l = $d->lead_id ? $allLeadsById->get($d->lead_id) : null;
            [$id, $label] = match ($type) {
                'branch' => [$d->branch_id ?: 'unassigned', $d->branch_id ?: 'Unassigned'],
                'team' => [$d->team_id ?: 'unassigned', $d->team_id ?: 'Unassigned'],
                'employee' => [$d->accountable_employee_id ?: 'unassigned', $d->accountable_employee_name ?: 'Unassigned'],
                default => $dimForLead($l, null, null),
            };
            $ensure($id, $label);
            $groups[$id]['dispositions_total']++;
            if ($d->status === 'completed') {
                $groups[$id]['dispositions_completed']++;
            }
        }

        $result = array_map(function (array $g): array {
            $calls = $g['call_count'];

            return [
                'dimension_id' => $g['dimension_id'],
                'dimension_label' => $g['dimension_label'],
                'call_count' => $calls,
                'answered_calls' => $g['answered_calls'],
                'answer_rate' => $calls > 0 ? round(($g['answered_calls'] / $calls) * 100, 2) : 0.0,
                'missed_calls' => $g['missed_calls'],
                'missed_call_rate' => $calls > 0 ? round(($g['missed_calls'] / $calls) * 100, 2) : 0.0,
                'average_talk_time_seconds' => $g['talk_samples'] > 0 ? round($g['talk_seconds'] / $g['talk_samples'], 1) : 0.0,
                'leads_created' => $g['leads_created'],
                'lead_conversions' => $g['lead_conversions'],
                'conversion_rate' => $g['leads_created'] > 0 ? round(($g['lead_conversions'] / $g['leads_created']) * 100, 2) : 0.0,
                'tasks_total' => $g['tasks_total'],
                'tasks_completed' => $g['tasks_completed'],
                'follow_up_completion_rate' => $g['tasks_total'] > 0 ? round(($g['tasks_completed'] / $g['tasks_total']) * 100, 2) : 0.0,
                'dispositions_total' => $g['dispositions_total'],
                'dispositions_completed' => $g['dispositions_completed'],
                'disposition_completion_rate' => $g['dispositions_total'] > 0 ? round(($g['dispositions_completed'] / $g['dispositions_total']) * 100, 2) : 0.0,
                'first_response_time_seconds' => $g['frt_count'] > 0 ? round($g['frt_sum'] / $g['frt_count'], 1) : null,
                'productivity_actions' => $calls + $g['dispositions_completed'] + $g['tasks_completed'],
            ];
        }, array_values($groups));

        $sortKey = in_array($filter->sortBy, [
            'call_count', 'answer_rate', 'lead_conversions', 'conversion_rate',
            'average_talk_time_seconds', 'missed_call_rate', 'follow_up_completion_rate',
            'disposition_completion_rate', 'productivity_actions', 'dimension_label',
        ], true) ? $filter->sortBy : 'call_count';

        usort($result, function (array $a, array $b) use ($sortKey, $filter): int {
            $cmp = $a[$sortKey] <=> $b[$sortKey];

            return $filter->sortDir === 'asc' ? $cmp : -$cmp;
        });

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseAttribution(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return [];
        }

        $stage = $decoded['stage'] ?? null;
        $stageLabel = is_array($stage) ? ($stage['label'] ?? null) : null;
        $stageConverted = false;
        if (is_array($stage)) {
            $optConverted = $stage['options']['converted'] ?? null;
            if ($optConverted === true) {
                $stageConverted = true;
            } elseif (is_string($stageLabel) && preg_match('/\b(converted|won|closed won)\b/i', $stageLabel)) {
                $stageConverted = true;
            }
        }

        return [
            'stage_id' => is_array($stage) ? ($stage['id'] ?? null) : null,
            'stage_label' => $stageLabel,
            'converted' => $stageConverted,
            'campaign_id' => is_array($decoded['campaign'] ?? null) ? ($decoded['campaign']['id'] ?? null) : null,
            'campaign_label' => is_array($decoded['campaign'] ?? null) ? ($decoded['campaign']['label'] ?? null) : null,
            'source_id' => is_array($decoded['source'] ?? null) ? ($decoded['source']['id'] ?? null) : null,
            'source_label' => is_array($decoded['source'] ?? null) ? ($decoded['source']['label'] ?? null) : null,
        ];
    }
}
