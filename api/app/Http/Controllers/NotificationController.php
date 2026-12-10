<?php

namespace App\Http\Controllers;

use App\Identity\WorkforceAccess;
use App\Workflow\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NotificationController
{
    public function __construct(private WorkforceAccess $access, private NotificationService $service) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'notification.read');
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'status' => ['nullable', 'string', 'max:48'],
            'category' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:200'],
        ]);
        $result = $this->service->paginateForEmployee(
            $actor->organization_id,
            $actor->id,
            (int) ($input['page'] ?? 1),
            (int) ($input['per_page'] ?? 20),
            $input['status'] ?? null,
            $input['category'] ?? null,
            $input['search'] ?? null,
        );

        return response()->json(['data' => $result['data'], 'meta' => $result['meta']]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'notification.read');
        $notification = $this->service->findForActor($id, $actor, $this->canOverride($actor));

        abort_unless($notification, 404);

        return response()->json(['data' => $notification]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'notification.read');
        abort_unless($this->service->markRead($id, $actor->organization_id, $actor->id), 404);

        return response()->json(['data' => ['id' => $id, 'status' => 'read']]);
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'notification.read');
        abort_unless($this->service->acknowledge($id, $actor->organization_id, $actor->id), 404);

        return response()->json(['data' => ['id' => $id, 'status' => 'acknowledged']]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'notification.read');
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $updated = $this->canOverride($actor)
            ? $this->service->cancelByOverride($id, $actor, $input['reason'])
            : $this->service->cancel($id, $actor->organization_id, $actor->id, $input['reason']);

        abort_unless($updated, 422, 'Notification cannot be cancelled.');

        return response()->json(['data' => ['id' => $id, 'status' => 'cancelled']]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $actor = $this->actor($request, 'notification.read');

        return response()->json(['data' => ['unread_count' => $this->service->unreadCount($actor->organization_id, $actor->id)]]);
    }

    public function deliveryStatus(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request, 'notification.read');
        $logs = $this->service->deliveryLogsForActor($id, $actor, $this->canOverride($actor));

        abort_unless($logs !== null, 404);

        return response()->json(['data' => $logs]);
    }

    private function canOverride(\stdClass $actor): bool
    {
        return in_array('workflow.override', $this->access->permissions($actor), true);
    }

    private function actor(Request $request, string $permission): \stdClass
    {
        return $this->access->authorize($request->attributes->get('workforce.employee'), $permission);
    }
}
