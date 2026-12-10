<?php

namespace App\Workflow;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class NotificationService
{
    public function __construct(private FcmService $fcm) {}

    public function paginateForEmployee(
        string $organizationId,
        string $employeeId,
        int $page,
        int $perPage,
        ?string $status = null,
        ?string $category = null,
        ?string $search = null
    ): array {
        $query = $this->baseQuery()
            ->where('n.organization_id', $organizationId)
            ->where('n.recipient_employee_id', $employeeId)
            ->where(function (Builder $q): void {
                $q->whereNull('n.expires_at')->orWhere('n.expires_at', '>', now('UTC'));
            });

        if ($status) {
            $query->where('n.status', $status);
        }
        if ($category) {
            $query->where('n.category', $category);
        }
        if ($search) {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('n.title', 'like', "%{$search}%")
                    ->orWhere('n.body', 'like', "%{$search}%")
                    ->orWhere('sender_user.name', 'like', "%{$search}%");
            });
        }

        $total = $query->count();
        $items = (clone $query)->orderByDesc('n.created_at')
            ->orderByDesc('n.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get($this->selectColumns())
            ->map(fn (stdClass $row) => $this->present($row))
            ->all();

        return [
            'data' => $items,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ];
    }

    public function paginateSent(
        string $organizationId,
        string $senderEmployeeId,
        int $page,
        int $perPage,
        ?string $search = null
    ): array {
        $query = $this->baseQuery()
            ->where('n.organization_id', $organizationId)
            ->where('n.sender_employee_id', $senderEmployeeId);

        if ($search) {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('n.title', 'like', "%{$search}%")
                    ->orWhere('n.body', 'like', "%{$search}%")
                    ->orWhere('recipient_user.name', 'like', "%{$search}%");
            });
        }

        $total = $query->count();
        $items = (clone $query)->orderByDesc('n.created_at')
            ->orderByDesc('n.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get($this->selectColumns())
            ->map(fn (stdClass $row) => $this->present($row))
            ->all();

        return [
            'data' => $items,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ];
    }

    /**
     * All active members across roles (Super Admin, Branch Admin, Team Leader, Employee)
     * in the same organization so users can connect and message inside the app.
     *
     * @return list<array<string, mixed>>
     */
    public function recipients(stdClass $actor, ?string $role = null, ?string $branchId = null, ?string $search = null): array
    {
        $activeFcmIds = DB::table('fcm_device_tokens')
            ->where('organization_id', $actor->organization_id)
            ->whereNull('revoked_at')
            ->distinct()
            ->pluck('employee_id')
            ->all();
        $fcmMap = array_flip($activeFcmIds);

        return DB::table('employees as e')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->leftJoin('teams as t', 't.id', '=', 'e.team_id')
            ->where('e.organization_id', $actor->organization_id)
            ->where('e.active', true)
            ->where('e.id', '!=', $actor->id)
            ->when($role !== null && $role !== '', fn (Builder $q) => $q->where('e.role', $role))
            ->when($branchId !== null && $branchId !== '', fn (Builder $q) => $q->where('e.branch_id', $branchId))
            ->when($search !== null && $search !== '', function (Builder $q) use ($search): void {
                $q->where(function (Builder $sub) use ($search): void {
                    $sub->where('u.name', 'like', "%{$search}%")
                        ->orWhere('b.name', 'like', "%{$search}%")
                        ->orWhere('t.name', 'like', "%{$search}%");
                });
            })
            ->orderByRaw("case e.role when 'super_admin' then 0 when 'branch_admin' then 1 when 'team_leader' then 2 else 3 end")
            ->orderBy('u.name')
            ->get([
                'e.id',
                'u.name',
                'e.role',
                'e.branch_id',
                'b.name as branch_name',
                'e.team_id',
                't.name as team_name',
                'e.extension',
            ])
            ->map(fn (stdClass $row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'role' => $row->role,
                'branch_id' => $row->branch_id,
                'branch_name' => $row->branch_name,
                'team_id' => $row->team_id,
                'team_name' => $row->team_name,
                'extension' => $row->extension,
                'fcm_ready' => isset($fcmMap[$row->id]),
            ])
            ->all();
    }

    /**
     * Send an in-app message (and push via FCM to registered devices) between any active users in the organization.
     *
     * @param  array{recipient_employee_ids: list<string>, title: string, body: string, reply_to_id?: ?string, thread_key?: ?string, action_url?: ?string}  $input
     * @return array{thread_key: string, sent_count: int, fcm_dispatched: int, fcm_delivered: int, notifications: list<array<string, mixed>>}
     */
    public function sendMessages(stdClass $actor, array $input): array
    {
        $recipientIds = array_values(array_unique(array_filter(
            $input['recipient_employee_ids'],
            fn (string $id): bool => $id !== '' && $id !== $actor->id,
        )));

        if ($recipientIds === []) {
            throw ValidationException::withMessages([
                'recipient_employee_ids' => 'Choose at least one active colleague to message.',
            ]);
        }

        $created = DB::transaction(function () use ($actor, $input, $recipientIds): array {
            $recipients = DB::table('employees as e')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->where('e.organization_id', $actor->organization_id)
                ->where('e.active', true)
                ->whereIn('e.id', $recipientIds)
                ->get(['e.id', 'e.branch_id', 'e.role', 'u.name'])
                ->keyBy('id');

            if ($recipients->count() !== count($recipientIds)) {
                throw ValidationException::withMessages([
                    'recipient_employee_ids' => 'One or more selected recipients are inactive or outside your organization.',
                ]);
            }

            $sender = DB::table('employees as e')
                ->join('users as u', 'u.id', '=', 'e.user_id')
                ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
                ->where('e.id', $actor->id)
                ->first(['e.id', 'e.role', 'u.name', 'b.name as branch_name']);

            $threadKey = $input['thread_key'] ?? null;
            $replyToId = $input['reply_to_id'] ?? null;
            if ($replyToId !== null && $replyToId !== '') {
                $parent = DB::table('notifications')
                    ->where('organization_id', $actor->organization_id)
                    ->where('notification_key', $replyToId)
                    ->where(function (Builder $q) use ($actor): void {
                        $q->where('recipient_employee_id', $actor->id)
                            ->orWhere('sender_employee_id', $actor->id);
                    })
                    ->first(['notification_key', 'thread_key']);
                abort_unless($parent !== null, 404);
                $threadKey = $parent->thread_key ?: $parent->notification_key;
            }
            $threadKey ??= (string) Str::ulid();

            $now = now('UTC');
            $actionUrl = $input['action_url'] ?? '/#communications/inbox';
            $metadata = json_encode([
                'sender_id' => $actor->id,
                'sender_name' => $sender?->name ?? 'Colleague',
                'sender_role' => $sender?->role ?? $actor->role,
                'sender_branch_name' => $sender?->branch_name,
                'reply_to_id' => $replyToId,
                'recipient_count' => count($recipientIds),
            ], JSON_THROW_ON_ERROR);

            $keys = [];
            foreach ($recipientIds as $recipientId) {
                $recipient = $recipients->get($recipientId);
                $key = (string) Str::ulid();
                DB::table('notifications')->insert([
                    'notification_key' => $key,
                    'organization_id' => $actor->organization_id,
                    'branch_id' => $recipient->branch_id,
                    'recipient_employee_id' => $recipient->id,
                    'sender_employee_id' => $actor->id,
                    'thread_key' => $threadKey,
                    'category' => 'message',
                    'title' => trim($input['title']),
                    'body' => trim($input['body']),
                    'action_url' => $actionUrl,
                    'metadata' => $metadata,
                    'status' => 'delivered',
                    'delivered_at' => $now,
                    'retry_attempts' => 0,
                    'max_retries' => 3,
                    'related_type' => 'message',
                    'related_id' => $threadKey,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('delivery_logs')->insert([
                    'delivery_key' => (string) Str::ulid(),
                    'notification_id' => $key,
                    'organization_id' => $actor->organization_id,
                    'channel' => 'inbox',
                    'status' => 'delivered',
                    'attempt_number' => 1,
                    'attempted_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $keys[] = $key;
            }

            return [
                'thread_key' => $threadKey,
                'keys' => $keys,
                'sender_name' => $sender?->name ?? 'Colleague',
            ];
        }, 3);

        $fcmDispatched = 0;
        $fcmDelivered = 0;
        $rows = $this->baseQuery()
            ->where('n.organization_id', $actor->organization_id)
            ->whereIn('n.notification_key', $created['keys'])
            ->orderBy('n.id')
            ->get($this->selectColumns());

        foreach ($rows as $row) {
            $push = $this->fcm->dispatchNotification(
                $row->notification_key,
                $row->organization_id,
                $row->recipient_employee_id,
                $created['sender_name'].': '.$row->title,
                $row->body,
                $row->action_url,
                [
                    'category' => 'message',
                    'thread_key' => $row->thread_key,
                    'sender_employee_id' => $actor->id,
                ],
            );
            $fcmDispatched += $push['dispatched'];
            $fcmDelivered += $push['delivered'];
        }

        return [
            'thread_key' => $created['thread_key'],
            'sent_count' => $rows->count(),
            'fcm_dispatched' => $fcmDispatched,
            'fcm_delivered' => $fcmDelivered,
            'notifications' => $rows->map(fn (stdClass $row) => $this->present($row))->all(),
        ];
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public function threadForActor(stdClass $actor, string $threadKey): ?array
    {
        $rows = $this->baseQuery()
            ->where('n.organization_id', $actor->organization_id)
            ->where(function (Builder $q) use ($threadKey): void {
                $q->where('n.thread_key', $threadKey)
                    ->orWhere('n.notification_key', $threadKey);
            })
            ->where(function (Builder $q) use ($actor): void {
                $q->where('n.recipient_employee_id', $actor->id)
                    ->orWhere('n.sender_employee_id', $actor->id);
            })
            ->orderBy('n.created_at')
            ->orderBy('n.id')
            ->get($this->selectColumns());

        if ($rows->isEmpty()) {
            return null;
        }

        return $rows->map(fn (stdClass $row) => $this->present($row))->all();
    }

    public function findForEmployee(string $id, string $organizationId, string $employeeId): ?array
    {
        $row = $this->visibleQuery($organizationId, $employeeId, false, null)
            ->where('n.notification_key', $id)
            ->first($this->selectColumns());

        return $row ? $this->present($row) : null;
    }

    public function findForActor(string $id, stdClass $actor, bool $override): ?array
    {
        $row = $this->visibleQuery($actor->organization_id, $actor->id, $override, $actor)
            ->where('n.notification_key', $id)
            ->first($this->selectColumns());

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
            ->where('n.notification_key', $id)
            ->whereIn('n.status', ['pending', 'delivered', 'failed'])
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
            ->where('n.notification_key', $notificationId)
            ->first(['n.notification_key']);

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
        $notification = $this->baseQuery()
            ->where('n.notification_key', $notificationId)
            ->where('n.organization_id', $organizationId)
            ->first($this->selectColumns());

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
                'attempt_number' => (int) $row->attempt_number,
                'attempted_at' => $row->attempted_at,
                'next_attempt_at' => $row->next_attempt_at,
            ])
            ->all();

        return ['notification' => $this->present($notification), 'delivery_logs' => $logs];
    }

    private function baseQuery(): Builder
    {
        return DB::table('notifications as n')
            ->leftJoin('employees as sender_emp', 'sender_emp.id', '=', 'n.sender_employee_id')
            ->leftJoin('users as sender_user', 'sender_user.id', '=', 'sender_emp.user_id')
            ->leftJoin('branches as sender_branch', 'sender_branch.id', '=', 'sender_emp.branch_id')
            ->leftJoin('employees as recipient_emp', 'recipient_emp.id', '=', 'n.recipient_employee_id')
            ->leftJoin('users as recipient_user', 'recipient_user.id', '=', 'recipient_emp.user_id');
    }

    /**
     * @return list<string>
     */
    private function selectColumns(): array
    {
        return [
            'n.*',
            'sender_user.name as sender_name',
            'sender_emp.role as sender_role',
            'sender_branch.name as sender_branch_name',
            'recipient_user.name as recipient_name',
            'recipient_emp.role as recipient_role',
        ];
    }

    private function visibleQuery(string $organizationId, string $employeeId, bool $override, ?stdClass $actor): Builder
    {
        $query = $this->baseQuery()->where('n.organization_id', $organizationId);

        if (! $override) {
            return $query->where(function (Builder $q) use ($employeeId): void {
                $q->where('n.recipient_employee_id', $employeeId)
                    ->orWhere('n.sender_employee_id', $employeeId);
            });
        }

        if ($actor !== null && $actor->role === 'branch_admin') {
            $query->where('n.branch_id', $actor->branch_id);
        }

        return $query;
    }

    private function present(stdClass $row): array
    {
        $metadata = $row->metadata ? json_decode($row->metadata, true) : null;

        return [
            'id' => $row->notification_key,
            'organization_id' => $row->organization_id,
            'branch_id' => $row->branch_id,
            'recipient_employee_id' => $row->recipient_employee_id,
            'recipient_name' => $row->recipient_name ?? null,
            'recipient_role' => $row->recipient_role ?? null,
            'sender_employee_id' => $row->sender_employee_id ?? ($metadata['sender_id'] ?? null),
            'sender_name' => $row->sender_name ?? ($metadata['sender_name'] ?? null),
            'sender_role' => $row->sender_role ?? ($metadata['sender_role'] ?? null),
            'sender_branch_name' => $row->sender_branch_name ?? ($metadata['sender_branch_name'] ?? null),
            'thread_key' => $row->thread_key ?? null,
            'category' => $row->category,
            'title' => $row->title,
            'body' => $row->body,
            'action_url' => $row->action_url,
            'metadata' => $metadata,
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
