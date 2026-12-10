<?php

namespace App\Workflow;

use App\Identity\PrivilegedAudit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

final class DeliveryOperations
{
    public function __construct(private ScheduleService $schedules, private PrivilegedAudit $audit) {}

    public function status(stdClass $actor): array
    {
        $failed = $this->notifications($actor)->where('status', 'failed')->orderBy('updated_at')->limit(50)
            ->get(['notification_key', 'title', 'recipient_employee_id', 'retry_attempts', 'max_retries', 'next_retry_at', 'updated_at'])
            ->map(fn (stdClass $row) => (array) $row)->all();
        $stalled = $this->scheduleQuery($actor)->where('status', 'active')
            ->whereNotNull('next_run_at')->where('next_run_at', '<=', now('UTC')->subMinutes(5))
            ->orderBy('next_run_at')->limit(50)->get(['schedule_key', 'title', 'next_run_at', 'recipient_employee_id'])
            ->map(fn (stdClass $row) => (array) $row)->all();
        $tasks = DB::table('tasks')->where('organization_id', $actor->organization_id)
            ->when($actor->role !== 'super_admin', fn (Builder $query) => $query->where('branch_id', $actor->branch_id));
        $slaMismatch = (clone $tasks)->whereNotNull('sla_due_at')->whereColumn('sla_due_at', '<', 'due_at');
        $reminderMismatch = DB::table('notifications as n')->join('tasks as t', 't.id', '=', 'n.related_id')
            ->where('n.organization_id', $actor->organization_id)->where('n.related_type', 'task')
            ->when($actor->role !== 'super_admin', fn (Builder $query) => $query->where('n.branch_id', $actor->branch_id))
            ->whereIn('n.status', ['pending', 'delivered', 'read', 'failed'])
            ->where(function (Builder $query): void {
                $query->whereIn('t.status', ['completed', 'cancelled'])
                    ->orWhereColumn('n.recipient_employee_id', '<>', 't.assigned_employee_id');
            });
        $missingLog = $this->notifications($actor)->whereIn('status', ['delivered', 'read', 'acknowledged'])
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('delivery_logs')
                ->whereColumn('delivery_logs.notification_id', 'notifications.notification_key'));

        return [
            'failed_notifications' => $failed,
            'stalled_schedules' => $stalled,
            'counts' => [
                'failed_notifications' => $this->notifications($actor)->where('status', 'failed')->count(),
                'stalled_schedules' => $this->scheduleQuery($actor)->where('status', 'active')
                    ->whereNotNull('next_run_at')->where('next_run_at', '<=', now('UTC')->subMinutes(5))->count(),
                'pending_retries' => $this->notifications($actor)->where('status', 'failed')->whereNotNull('next_retry_at')->count(),
            ],
            'consistency' => [
                'sla_before_due' => $slaMismatch->count(),
                'stale_task_reminders' => $reminderMismatch->count(),
                'inbox_without_delivery_log' => $missingLog->count(),
            ],
            'workers' => DB::table('workflow_worker_status')->orderBy('job')->get()
                ->map(fn (stdClass $row) => [
                    'job' => $row->job,
                    'last_started_at' => $row->last_started_at,
                    'last_completed_at' => $row->last_completed_at,
                    'last_failed_at' => $row->last_failed_at,
                    'failure_count' => (int) $row->failure_count,
                    'last_error_type' => $row->last_error_type,
                ])->all(),
            'channels' => ['inbox', 'fcm'],
            'fcm' => [
                'enabled' => (bool) config('firebase.fcm.enabled', true),
                'active_devices' => DB::table('fcm_device_tokens')
                    ->where('organization_id', $actor->organization_id)
                    ->whereNull('revoked_at')
                    ->count(),
            ],
        ];
    }

    public function recover(stdClass $actor, string $kind, string $id, string $reason): array
    {
        if ($kind === 'notification') {
            return DB::transaction(function () use ($actor, $id, $reason): array {
                $row = $this->notifications($actor)->where('notification_key', $id)->lockForUpdate()->first();
                abort_unless($row, 404);
                abort_unless($row->status === 'failed' && (int) $row->max_retries > 0, 422,
                    'Only failed inbox notifications with a retry policy can be recovered.');
                DB::table('notifications')->where('notification_key', $id)->update([
                    'retry_attempts' => 0, 'next_retry_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $this->audit->structure($actor, 'notification', $id, $row->branch_id, 'recovery_requested', $reason);

                return ['id' => $id, 'status' => 'retry_queued'];
            }, 3);
        }

        abort_unless($kind === 'schedule', 422);
        $row = $this->scheduleQuery($actor)->where('schedule_key', $id)->first();
        abort_unless($row, 404);
        abort_unless($row->status === 'active' && $row->next_run_at && $row->next_run_at <= now('UTC'), 422,
            'Only a due active schedule can be recovered.');
        $this->audit->structure($actor, 'schedule', $id, $row->branch_id, 'recovery_requested', $reason);
        $count = $this->schedules->deliverDue($id);

        return ['id' => $id, 'status' => $count > 0 ? 'delivered' : 'checked'];
    }

    private function notifications(stdClass $actor): Builder
    {
        return DB::table('notifications')->where('organization_id', $actor->organization_id)
            ->when($actor->role !== 'super_admin', fn (Builder $query) => $query->where('branch_id', $actor->branch_id));
    }

    private function scheduleQuery(stdClass $actor): Builder
    {
        return DB::table('reminder_schedules')->where('organization_id', $actor->organization_id)
            ->when($actor->role !== 'super_admin', fn (Builder $query) => $query->where('branch_id', $actor->branch_id));
    }
}
