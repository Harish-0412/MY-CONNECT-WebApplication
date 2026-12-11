<?php

namespace App\Http\Controllers;

use App\Identity\WorkforceAccess;
use App\Reporting\ReconciliationService;
use App\Reporting\ReportExportService;
use App\Reporting\ReportingService;
use App\Reporting\RollupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use stdClass;

final class ReportController
{
    public function __construct(
        private WorkforceAccess $access,
        private ReportingService $reporting,
        private RollupService $rollups,
        private ReconciliationService $reconciliation,
        private ReportExportService $exports,
    ) {}

    public function options(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reporting->filterOptions($this->actor($request))]);
    }

    public function dashboard(Request $request, string $type): JsonResponse
    {
        $input = $this->validateFilterInput($request);

        return response()->json(['data' => $this->reporting->dashboard($this->actor($request), $type, $input)]);
    }

    public function drillDown(Request $request, string $entity): JsonResponse
    {
        $input = $this->validateFilterInput($request);

        return response()->json($this->reporting->drillDown($this->actor($request), $entity, $input));
    }

    public function snapshots(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');

        return response()->json([
            'data' => [
                'snapshots' => $this->rollups->listSnapshots($actor),
                'runs' => $this->rollups->listRuns($actor),
            ],
        ]);
    }

    public function createSnapshot(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate([
            'snapshot_type' => ['required', Rule::in(['daily', 'hourly', 'manual'])],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json([
            'data' => $this->rollups->createSnapshot(
                $actor,
                $input['snapshot_type'],
                $input['from'],
                $input['to'],
                $input['reason'] ?? null,
            ),
        ], 201);
    }

    public function rebuildRollups(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'granularity' => ['sometimes', Rule::in(['daily', 'hourly', 'both'])],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return response()->json([
            'data' => $this->rollups->rebuild(
                $actor->organization_id,
                $input['from'],
                $input['to'],
                $input['granularity'] ?? 'both',
                $actor->id,
                $input['reason'],
            ),
        ]);
    }

    public function usageReconciliation(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate([
            'discrepancy_type' => ['nullable', Rule::in(['matched', 'missing_internal', 'missing_provider', 'duplicate_event', 'duration_mismatch', 'cost_mismatch'])],
            'resolution_status' => ['nullable', Rule::in(['unresolved', 'resolved', 'ignored'])],
            'page' => ['integer', 'min:1', 'max:1000000'],
        ]);

        return response()->json($this->reconciliation->listUsageReconciliations($actor, $input));
    }

    public function ingestProviderUsage(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate([
            'batch_id' => ['nullable', 'string', 'max:64'],
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*.provider' => ['required', 'string', 'max:32'],
            'records.*.provider_account_key' => ['required', 'string', 'max:64'],
            'records.*.provider_call_id' => ['required', 'string', 'max:120'],
            'records.*.direction' => ['nullable', Rule::in(['outbound', 'inbound'])],
            'records.*.provider_status' => ['required', 'string', 'max:64'],
            'records.*.usage_period_start' => ['required', 'date'],
            'records.*.usage_period_end' => ['required', 'date'],
            'records.*.duration_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            'records.*.billable_duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'records.*.provider_cost' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'records.*.currency' => ['nullable', 'string', 'max:8'],
        ]);

        return response()->json([
            'data' => $this->reconciliation->ingestUsageRecords($actor, $input['records'], $input['batch_id'] ?? null),
        ], 201);
    }

    public function runUsageReconciliation(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json([
            'data' => $this->reconciliation->runUsageReconciliation($actor, $input['from'], $input['to']),
        ]);
    }

    public function billing(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');

        return response()->json(['data' => $this->reconciliation->listBilling($actor)]);
    }

    public function saveRateCard(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate([
            'provider' => ['required', 'string', 'max:32'],
            'provider_account_key' => ['required', 'string', 'max:64'],
            'usage_category' => ['required', Rule::in(['outbound_voice', 'inbound_voice', 'connected_minute'])],
            'rate_per_minute' => ['required', 'numeric', 'min:0', 'max:10000'],
            'billing_unit_seconds' => ['nullable', 'integer', 'min:1', 'max:3600'],
            'currency' => ['nullable', 'string', 'max:8'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json(['data' => $this->reconciliation->saveRateCard($actor, $input)], 201);
    }

    public function reconcileBilling(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate([
            'billing_period_start' => ['required', 'date_format:Y-m-d'],
            'billing_period_end' => ['required', 'date_format:Y-m-d'],
            'provider' => ['required', 'string', 'max:32'],
            'provider_account_key' => ['required', 'string', 'max:64'],
            'usage_category' => ['required', Rule::in(['outbound_voice', 'inbound_voice', 'connected_minute'])],
            'provider_reported_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'review_notes' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->reconciliation->reconcileBilling($actor, $input)], 201);
    }

    public function reviewBilling(Request $request, string $id): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate([
            'status' => ['required', Rule::in(['matched', 'variance_flagged', 'approved'])],
            'review_notes' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return response()->json(['data' => $this->reconciliation->reviewBilling($actor, $id, $input)]);
    }

    public function listExports(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'crm.read');

        return response()->json(['data' => $this->exports->list($actor)]);
    }

    public function requestExport(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $input = $request->validate([
            'dashboard_type' => ['required', Rule::in(['branch', 'team', 'employee', 'campaign', 'source'])],
            'format' => ['required', Rule::in(['csv', 'xlsx'])],
        ] + $this->filterRules());

        return response()->json([
            'data' => $this->exports->requestExport($actor, $input['dashboard_type'], $input['format'], $input, $request->ip()),
        ], 202);
    }

    public function exportStatus(Request $request, string $id): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'crm.read');

        return response()->json(['data' => $this->exports->status($actor, $id)]);
    }

    public function downloadExport(Request $request, string $id): Response
    {
        $actor = $this->access->authorize($this->actor($request), 'crm.read');
        $file = $this->exports->download($actor, $id, $request->ip());

        return response($file['content'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFilterInput(Request $request): array
    {
        return $request->validate($this->filterRules());
    }

    /**
     * @return array<string, mixed>
     */
    private function filterRules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'granularity' => ['nullable', Rule::in(['daily', 'hourly'])],
            'branch_id' => ['nullable', 'string', 'max:48'],
            'department_id' => ['nullable', 'string', 'max:48'],
            'team_id' => ['nullable', 'string', 'max:48'],
            'employee_id' => ['nullable', 'string', 'max:48'],
            'campaign_id' => ['nullable', 'string', 'max:48'],
            'source_id' => ['nullable', 'string', 'max:48'],
            'direction' => ['nullable', Rule::in(['outbound', 'inbound'])],
            'call_status' => ['nullable', Rule::in(['requested', 'ringing', 'connected', 'terminal', 'completed', 'missed', 'no_answer', 'busy', 'failed', 'cancelled'])],
            'stage_id' => ['nullable', 'string', 'max:48'],
            'disposition_id' => ['nullable', 'string', 'max:48'],
            'sort_by' => ['nullable', 'string', 'max:48'],
            'sort_dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    private function actor(Request $request): stdClass
    {
        return $request->attributes->get('workforce.employee');
    }
}
