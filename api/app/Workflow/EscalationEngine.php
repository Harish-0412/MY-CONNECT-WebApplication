<?php

namespace App\Workflow;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class EscalationEngine
{
    /**
     * Check for notifications that need escalation and process them.
     *
     * Rules structure:
     * - after_minutes: int - minutes after delivery before escalation
     * - levels: array of ['role' => 'team_leader'|'branch_admin'|'super_admin', 'delay_minutes' => int]
     */
    public function processEscalations(): int
    {
        $now = now('UTC');
        $count = 0;

        $pending = DB::table('notifications')
            ->whereIn('status', ['delivered', 'read', 'escalated'])
            ->where(function ($q) use ($now) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->whereNotNull('delivered_at')
            ->get();

        foreach ($pending as $notification) {
            $deliveredAt = Carbon::parse($notification->delivered_at, 'UTC');
            $minutesSinceDelivery = $deliveredAt->diffInMinutes($now);

            // Check if schedule has escalation rules
            $scheduleRules = $this->getEscalationRules($notification);
            if (! $scheduleRules || ! isset($scheduleRules['after_minutes'])
                || $minutesSinceDelivery < $scheduleRules['after_minutes']) {
                continue;
            }

            $escalated = DB::transaction(function () use ($notification, $scheduleRules, $minutesSinceDelivery): bool {
                $current = DB::table('notifications')->where('notification_key', $notification->notification_key)
                    ->lockForUpdate()->first();
                if (! $current || ! in_array($current->status, ['delivered', 'read', 'escalated'], true)) {
                    return false;
                }

                return $this->escalateNotification($current, $scheduleRules, $minutesSinceDelivery);
            }, 3);
            if ($escalated) {
                $count++;
            }
        }

        return $count;
    }

    public function getEscalationRules(stdClass $notification): ?array
    {
        // Try to find related schedule
        if ($notification->related_type === 'schedule' && $notification->related_id) {
            $schedule = DB::table('reminder_schedules')
                ->where('schedule_key', $notification->related_id)
                ->where('organization_id', $notification->organization_id)
                ->first();

            if ($schedule && $schedule->escalation_rules) {
                return json_decode($schedule->escalation_rules, true);
            }
        }

        return null;
    }

    public function escalateNotification(stdClass $notification, array $rules, int $minutesSinceDelivery): bool
    {
        $levels = $rules['levels'] ?? [];
        if (empty($levels)) {
            return false;
        }

        // Advance one configured level at a time, even after a delayed worker run.
        $currentLevel = null;
        foreach ($levels as $level) {
            if ($minutesSinceDelivery < ($level['delay_minutes'] ?? PHP_INT_MAX)) {
                break;
            }
            $alreadySent = DB::table('escalation_events')
                ->where('notification_id', $notification->notification_key)
                ->where('escalation_level', $level['role'])->exists();
            if (! $alreadySent) {
                $currentLevel = $level;
                break;
            }
        }

        if (! $currentLevel) {
            return false;
        }

        // Find the target employee with the target role
        $targetEmployee = $this->findEmployeeByRole(
            $notification->organization_id,
            $notification->branch_id,
            $currentLevel['role'],
            $notification->recipient_employee_id,
        );

        if (! $targetEmployee) {
            return false;
        }

        $now = now('UTC');

        // Record escalation event
        DB::table('escalation_events')->insert([
            'escalation_key' => (string) Str::ulid(),
            'organization_id' => $notification->organization_id,
            'notification_id' => $notification->notification_key,
            'trigger_type' => 'time_based',
            'from_employee_id' => $notification->recipient_employee_id,
            'to_employee_id' => $targetEmployee,
            'escalation_level' => $currentLevel['role'],
            'reason' => "Notification not acknowledged after {$minutesSinceDelivery} minutes",
            'context' => json_encode([
                'original_recipient' => $notification->recipient_employee_id,
                'minutes_since_delivery' => $minutesSinceDelivery,
                'category' => $notification->category,
            ]),
            'escalated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Create escalated notification for the target
        $escalatedKey = (string) Str::ulid();
        DB::table('notifications')->insert([
            'notification_key' => $escalatedKey,
            'organization_id' => $notification->organization_id,
            'branch_id' => $notification->branch_id,
            'recipient_employee_id' => $targetEmployee,
            'category' => $notification->category,
            'title' => '[Escalated] '.$notification->title,
            'body' => $notification->body."\n\nThis was escalated because the original recipient did not acknowledge within the required time.",
            'action_url' => $notification->action_url,
            'metadata' => json_encode(['escalated_from' => $notification->notification_key]),
            'status' => 'delivered',
            'delivered_at' => $now,
            'related_type' => 'escalation',
            'related_id' => $notification->notification_key,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('delivery_logs')->insert([
            'delivery_key' => (string) Str::ulid(),
            'notification_id' => $escalatedKey,
            'organization_id' => $notification->organization_id,
            'channel' => 'inbox',
            'status' => 'delivered',
            'attempt_number' => 1,
            'attempted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Mark original as escalated
        DB::table('notifications')
            ->where('notification_key', $notification->notification_key)
            ->update([
                'status' => 'escalated',
                'updated_at' => $now,
            ]);

        DB::afterCommit(function () use ($escalatedKey, $notification, $targetEmployee): void {
            app(FcmService::class)->dispatchNotification(
                $escalatedKey,
                $notification->organization_id,
                $targetEmployee,
                '[Escalated] '.$notification->title,
                $notification->body."\n\nThis was escalated because the original recipient did not acknowledge within the required time.",
                $notification->action_url ?? '/#communications/inbox',
                ['category' => 'escalation', 'escalated_from' => $notification->notification_key],
            );
        });

        return true;
    }

    private function findEmployeeByRole(string $organizationId, ?string $branchId, string $role, string $recipientId): ?string
    {
        $query = DB::table('employees')
            ->where('organization_id', $organizationId)
            ->where('role', $role)
            ->where('active', true);

        if ($role !== 'super_admin' && $branchId) {
            $query->where('branch_id', $branchId);
        }

        if ($role === 'team_leader') {
            $teamId = DB::table('employees')->where('id', $recipientId)->value('team_id');
            if ($teamId === null) {
                return null;
            }
            $query->where('team_id', $teamId);
        }

        $employee = $query->first();

        return $employee?->id;
    }
}
