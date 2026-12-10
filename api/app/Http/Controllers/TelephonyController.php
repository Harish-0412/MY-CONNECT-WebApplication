<?php

namespace App\Http\Controllers;

use App\Identity\WorkforceAccess;
use App\Telephony\CallLifecycleService;
use App\Telephony\CallService;
use App\Telephony\DispositionService;
use App\Telephony\TaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use stdClass;

final class TelephonyController
{
    public function __construct(
        private WorkforceAccess $access,
        private CallService $calls,
        private CallLifecycleService $lifecycle,
        private DispositionService $dispositions,
        private TaskService $tasks,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'state' => ['nullable', Rule::in(['requested', 'ringing', 'connected', 'terminal'])],
            'direction' => ['nullable', Rule::in(['outbound', 'inbound'])],
            'page' => ['integer', 'min:1', 'max:1000000'],
        ]);

        return response()->json($this->calls->list($this->actor($request), $input));
    }

    public function admissionContext(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->calls->admissionContext($this->actor($request))]);
    }

    public function updateEndpoint(Request $request): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'telephony.call');
        $input = $request->validate([
            'endpoint' => ['required', 'string', 'max:32'],
            'country' => ['nullable', 'string', 'size:2'],
        ]);

        return response()->json(['data' => $this->calls->updateEndpoint($actor, $input)]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
            'lead_id' => ['nullable', 'string', 'max:48', 'required_without:destination'],
            'destination' => ['nullable', 'string', 'max:32', 'required_without:lead_id'],
            'country' => ['nullable', 'string', 'size:2'],
            'purpose' => ['nullable', Rule::in(['lead_follow_up', 'manual', 'callback'])],
        ]);

        $result = $this->calls->initiate($this->actor($request), $input);

        return response()->json(['data' => $result['call'], 'replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->calls->show($this->actor($request), $id)]);
    }

    public function abort(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->calls->abort($this->actor($request), $id)]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->calls->delete($this->actor($request), $id);

        return response()->noContent();
    }

    public function simulate(Request $request, string $id): JsonResponse
    {
        $input = $request->validate([
            'type' => ['required', Rule::in(['initiated', 'ringing', 'answered', 'transferred', 'terminal', 'missed', 'recording_ready'])],
            'event_id' => ['nullable', 'string', 'max:160'],
            'terminal_outcome' => ['nullable', Rule::in(['completed', 'busy', 'no_answer', 'failed', 'missed', 'cancelled'])],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);

        $result = $this->calls->simulateEvent($this->actor($request), $id, $input);

        return response()->json(['data' => $result['call'], 'ingest' => $result['ingest']]);
    }

    public function disposition(Request $request, string $id): JsonResponse
    {
        $input = $request->validate([
            'request_id' => ['nullable', 'uuid'],
            'one_tap' => ['nullable', 'boolean'],
            'catalog_item_id' => ['nullable', 'ulid'],
            'outcome_label' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:500'],
            'stage_id' => ['nullable', 'ulid'],
            'follow_up_at' => ['nullable', 'date'],
            'follow_up_title' => ['nullable', 'string', 'max:180'],
            'create_retry_task' => ['nullable', 'boolean'],
        ]);

        $result = $this->dispositions->submit($this->actor($request), $id, $input);

        return response()->json([
            'data' => $this->calls->show($this->actor($request), $result['call_id']),
            'replayed' => $result['replayed'],
        ]);
    }

    public function pendingDispositions(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'supervisor_queue', 'completed'])],
            'include_completed' => ['nullable', 'boolean'],
            'page' => ['integer', 'min:1', 'max:1000000'],
        ]);

        return response()->json($this->dispositions->list($this->actor($request), $input));
    }

    public function correctDisposition(Request $request, string $id): JsonResponse
    {
        $actor = $this->access->authorize($this->actor($request), 'telephony.dispositions.resolve');
        $input = $request->validate([
            'request_id' => ['nullable', 'uuid'],
            'catalog_item_id' => ['nullable', 'ulid'],
            'outcome_label' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $result = $this->dispositions->correct($actor, $id, $input);

        return response()->json([
            'data' => $this->calls->show($actor, $result['call_id']),
        ]);
    }

    public function tasks(Request $request): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'completed', 'cancelled', 'escalated'])],
            'kind' => ['nullable', Rule::in(['follow_up', 'missed_call_callback'])],
            'overdue' => ['nullable', 'boolean'],
            'page' => ['integer', 'min:1', 'max:1000000'],
        ]);

        return response()->json($this->tasks->list($this->actor($request), $input));
    }

    public function updateTask(Request $request, string $id): JsonResponse
    {
        $input = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'completed', 'cancelled', 'escalated'])],
            'due_at' => ['nullable', 'date'],
            'assigned_employee_id' => ['nullable', 'string', 'max:48'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->tasks->update($this->actor($request), $id, $input)]);
    }

    public function callTask(Request $request, string $id): JsonResponse
    {
        $input = $request->validate([
            'request_id' => ['required', 'uuid'],
        ]);

        $result = $this->tasks->placeCallback($this->actor($request), $id, $input);

        return response()->json(['data' => $result['call'], 'replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
    }

    public function inbox(Request $request): JsonResponse
    {
        $request->validate(['page' => ['integer', 'min:1', 'max:1000000']]);

        return response()->json($this->calls->inbox($this->actor($request)));
    }

    public function reconcile(Request $request): JsonResponse
    {
        $this->access->authorize($this->actor($request), 'governance.manage');
        $input = $request->validate(['limit' => ['integer', 'min:1', 'max:200']]);

        return response()->json(['data' => $this->lifecycle->reconcileStaleCalls((int) ($input['limit'] ?? 50))]);
    }

    private function actor(Request $request): stdClass
    {
        return $request->attributes->get('workforce.employee');
    }
}
