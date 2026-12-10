<?php

namespace App\Workflow;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

class NotificationService
{
    public function paginateForEmployee(
        string $organizationId,
        string $employeeId,
        int $page,
        int $perPage,
        ?string $status = null,
        ?string $category = null,
        ?string $search = null
    ): array {
        $query = DB::table('notifications')
            ->where('organization_id', $organizationId)
            ->where('recipient_employee_id', $employeeId)
            ->where(function (Builder $q): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now('UTC'));
            });

        if ($status) {
            $query->where('status', $status);
        }
        if ($category) {
            $query->where('category', $category);
        }
        if ($search) {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('body', 'like', "%{$search}%");
            });
        }

        $total = $query->count();
        $items = (clone $query)->orderByDesc('created_at')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(fn (stdClass $row) => $this->present($row))
            ->all();

        return [
            'data' => $items,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ];
    }

    public function findForEmployee(string $id, string $organizationId, string $employeeId): ?array
    {
        $row = $this->visibleQuery($organizationId, $employeeId, false, null)
            ->where('notification_key', $id)
            ->first();

        return $row ? $this->present($row) : null;
    }

    public function findForActor(string $id, stdClass $actor, bool $override): ?array
    {
        $row = $this->visibleQuery($actor->organization_id, $actor->id, $override, $actor)
            ->where('notification_key', $id)
            ->first();

        return $row ? $this->present($row) : null;
    }

    public function markRead(string $id, string $organizationId, string $employeeId): bool
    {
        $now = now('UTC');

        return DB::table('notifications')
            ->where('notification_key', $id)
            ->where('organization_id', $organizationId)
            ->where('recipient_employee_id', $employeeId)
            ->whereIn('status', ['delivered', 'pending'])
            ->update(['status' => 'read', 'read_at' => $now, 'updated_at' => $now]) > 0;
    }

    public function acknowledge(string $id, string $organizationId, string $employeeId): bool
    {
        $now = now('UTC');

        return DB::table('notifications')
            ->where('notification_key', $id)
            ->where('organization_id', $organizationId)
            ->where('recipient_employee_id', $employeeId)
            ->whereIn('status', ['delivered', 'read'])
            ->update(['status' => 'acknowledged', 'acknowledged_at' => $now, 'updated_at' => $now]) > 0;
    }

    public function cancel(string $id, string $organizationId, string $employeeId, string $reason): bool
    {
        $now = now('UTC');

        return DB::table('notifications')
            ->where('notification_key', $id)
            ->where('organization_id', $organizationId)
            ->where('recipient_employee_id', $employeeId)
            ->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'cancelled', 'next_retry_at' => null, 'updated_at' => $now]) > 0;
    }

    public function cancelByOverride(string $id, stdClass $actor, string $reason): bool
    {
        $now = now('UTC');

        return $this->visibleQuery($actor->organization_id, $actor->id, true, $actor)
            ->where('notification_key', $id)
            ->whereIn('status', ['pending', 'delivered', 'failed'])
            ->update(['status' => 'cancelled', 'next_retry_at' => null, 'updated_at' => $now]) > 0;
    }

    public function unreadCount(string $organizationId, string $employeeId): int
    {
        return DB::table('notifications')
            ->where('organization_id', $organizationId)
            ->where('recipient_employee_id', $employeeId)
            ->whereIn('status', ['pending', 'delivered'])
            ->count();
    }

    /** @return list<array<string, mixed>>|null */
    public function deliveryLogsForActor(string $notificationId, stdClass $actor, bool $override): ?array
    {
        $notification = $this->visibleQuery($actor->organization_id, $actor->id, $override, $actor)
            ->where('notification_key', $notificationId)
            ->first();

        if (! $notification) {
            return null;
        }

        return DB::table('delivery_logs')
            ->where('notification_id', $notificationId)
            ->where('organization_id', $actor->organization_id)
            ->orderByDesc('attempted_at')
            ->get()
            ->map(fn (stdClass $row) => [
                'id' => $row->delivery_key,
                'channel' => $row->channel,
                'status' => $row->status,
                'error_message' => $row->error_message,
                'attempt_number' => (int) $row->attempt_number,
                'attempted_at' => $row->attempted_at,
                'next_attempt_at' => $row->next_attempt_at,
            ])
            ->all();
    }

    public function deliveryLogs(string $notificationId, string $organizationId): ?array
    {
        $notification = DB::table('notifications')
            ->where('notification_key', $notificationId)
            ->where('organization_id', $organizationId)
            ->first();

        if (! $notification) {
            return null;
        }

        $logs = DB::table('delivery_logs')
            ->where('notification_id', $notificationId)
            ->orderByDesc('attempted_at')
            ->get()
            ->map(fn (stdClass $row) => [
                'id' => $row->delivery_key,
                'channel' => $row->channel,
                'status' => $row->status,
                'error_message' => $row->error_message,
                'attempt_number' => $row->attempt_number,
                'attempted_at' => $row->attempted_at,
                'next_attempt_at' => $row->next_attempt_at,
            ])
            ->all();

        return ['notification' => $this->present($notification), 'delivery_logs' => $logs];
    }

    private function visibleQuery(string $organizationId, string $employeeId, bool $override, ?stdClass $actor): Builder
    {
        $query = DB::table('notifications')->where('organization_id', $organizationId);

        if (! $override) {
            return $query->where('recipient_employee_id', $employeeId);
        }

        if ($actor !== null && $actor->role === 'branch_admin') {
            $query->where('branch_id', $actor->branch_id);
        }

        return $query;
    }

    private function present(stdClass $row): array
    {
        return [
            'id' => $row->notification_key,
            'organization_id' => $row->organization_id,
            'branch_id' => $row->branch_id,
            'recipient_employee_id' => $row->recipient_employee_id,
            'category' => $row->category,
            'title' => $row->title,
            'body' => $row->body,
            'action_url' => $row->action_url,
            'metadata' => $row->metadata ? json_decode($row->metadata, true) : null,
            'status' => $row->status,
            'delivered_at' => $row->delivered_at,
            'read_at' => $row->read_at,
            'acknowledged_at' => $row->acknowledged_at,
            'expires_at' => $row->expires_at,
            'retry_attempts' => (int) $row->retry_attempts,
            'max_retries' => (int) $row->max_retries,
            'next_retry_at' => $row->next_retry_at,
            'related_type' => $row->related_type,
            'related_id' => $row->related_id,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }
}
