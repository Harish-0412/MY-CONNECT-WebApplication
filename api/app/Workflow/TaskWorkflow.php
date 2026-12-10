<?php

namespace App\Workflow;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TaskWorkflow
{
    public function __construct(private TaskPolicy $policies) {}

    public function deadlines(string $organizationId, ?string $branchId, string $kind, CarbonImmutable $origin, ?CarbonImmutable $explicitDue = null): array
    {
        $policy = $this->policies->find($organizationId, $branchId, $kind);
        $due = $explicitDue ?? $origin->addMinutes($policy?->due_after_minutes ?? 0);

        return [$due, $policy ? $due->addMinutes($policy->sla_after_minutes) : null];
    }

    public function syncLead(string $organizationId, string $branchId, string $leadId, string $title, ?string $ownerId, ?string $teamId): void
    {
        $policy = $this->policies->find($organizationId, $branchId, 'lead_follow_up');
        $task = DB::table('tasks')->where('dedupe_key', 'lead:'.$leadId)->lockForUpdate()->first();
        if (! $policy && ! $task) {
            return;
        }
        $now = CarbonImmutable::now('UTC');
        if ($task) {
            if (in_array($task->status, ['completed', 'cancelled'], true)) {
                return;
            }
            DB::table('tasks')->where('id', $task->id)->update([
                'assigned_employee_id' => $ownerId,
                'team_id' => $teamId,
                'title' => $title,
                'status' => 'open',
                'updated_at' => $now->format('Y-m-d H:i:s.u'),
            ]);
            $this->cancelReminders($task->id);

            return;
        }
        [$due, $sla] = $this->deadlines($organizationId, $branchId, 'lead_follow_up', $now);
        DB::table('tasks')->insert([
            'id' => (string) Str::ulid(), 'organization_id' => $organizationId, 'branch_id' => $branchId,
            'team_id' => $teamId, 'assigned_employee_id' => $ownerId, 'lead_id' => $leadId,
            'kind' => 'lead_follow_up', 'dedupe_key' => 'lead:'.$leadId, 'title' => $title,
            'status' => 'open',
            'due_at' => $due->format('Y-m-d H:i:s.u'),
            'sla_due_at' => $sla?->format('Y-m-d H:i:s.u'),
            'created_at' => $now->format('Y-m-d H:i:s.u'), 'updated_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function backfillLeads(string $organizationId, ?string $branchId): int
    {
        $count = 0;
        DB::table('crm_leads')->join('crm_contacts', 'crm_contacts.id', '=', 'crm_leads.contact_id')
            ->join('branches', 'branches.id', '=', 'crm_contacts.branch_id')
            ->where('branches.organization_id', $organizationId)
            ->when($branchId !== null, fn ($q) => $q->where('crm_contacts.branch_id', $branchId))
            ->select('crm_leads.id as id')
            ->orderBy('crm_leads.id')
            ->chunkById(100, function ($leads) use ($organizationId, &$count): void {
                foreach ($leads as $lead) {
                    DB::transaction(function () use ($organizationId, $lead, &$count): void {
                        DB::table('organizations')->where('id', $organizationId)->lockForUpdate()->first();
                        $current = DB::table('crm_leads')->join('crm_contacts', 'crm_contacts.id', '=', 'crm_leads.contact_id')
                            ->where('crm_leads.id', $lead->id)->lockForUpdate()
                            ->first(['crm_leads.id', 'crm_leads.title', 'crm_leads.owner_id', 'crm_leads.team_id', 'crm_contacts.branch_id']);
                        if ($current && ! DB::table('tasks')->where('dedupe_key', 'lead:'.$current->id)->exists()) {
                            $this->syncLead($organizationId, $current->branch_id, $current->id,
                                $current->title, $current->owner_id, $current->team_id);
                            $count++;
                        }
                    }, 3);
                }
            }, 'crm_leads.id', 'id');

        return $count;
    }

    public function cancelReminders(string $taskId): void
    {
        DB::table('notifications')->where('related_type', 'task')->where('related_id', $taskId)
            ->whereIn('status', ['pending', 'delivered', 'read', 'failed'])
            ->update(['status' => 'cancelled', 'next_retry_at' => null, 'updated_at' => now('UTC')]);
    }

    public function sendDueReminders(): int
    {
        $now = CarbonImmutable::now('UTC');
        $lookahead = DB::table('workflow_task_policies')->whereNotNull('reminder_before_minutes')
            ->max('reminder_before_minutes');
        if ($lookahead === null) {
            return 0;
        }
        $sent = 0;
        DB::table('tasks')->whereIn('status', ['open', 'escalated'])
            ->whereNotNull('assigned_employee_id')
            ->where('due_at', '<=', $now->addMinutes((int) $lookahead)->format('Y-m-d H:i:s.u'))
            ->chunkById(200, function ($tasks) use ($now, &$sent): void {
                foreach ($tasks as $candidate) {
                    $policy = $this->policies->find($candidate->organization_id, $candidate->branch_id, $candidate->kind);
                    if ($policy?->reminder_before_minutes === null
                        || CarbonImmutable::parse($candidate->due_at, 'UTC')->subMinutes($policy->reminder_before_minutes)->greaterThan($now)) {
                        continue;
                    }
                    $pushPayload = null;
                    $sent += DB::transaction(function () use ($candidate, $now, &$pushPayload): int {
                        $task = DB::table('tasks')->where('id', $candidate->id)->lockForUpdate()->first();
                        if (! $task || ! in_array($task->status, ['open', 'escalated'], true) || ! $task->assigned_employee_id) {
                            return 0;
                        }
                        $employee = DB::table('employees')->where('id', $task->assigned_employee_id)
                            ->where('organization_id', $task->organization_id)->where('active', true)->first();
                        if (! $employee || ($task->branch_id !== null && $employee->branch_id !== $task->branch_id)) {
                            return 0;
                        }
                        $scheduledFor = CarbonImmutable::parse($task->due_at, 'UTC')->startOfSecond();
                        $existing = DB::table('notifications')->where('related_type', 'task')->where('related_id', $task->id)
                            ->where('recipient_employee_id', $employee->id)->where('scheduled_for', $scheduledFor)->first();
                        if ($existing && $existing->status !== 'cancelled') {
                            return 0;
                        }
                        if ($existing) {
                            DB::table('notifications')->where('notification_key', $existing->notification_key)->update([
                                'status' => 'delivered', 'delivered_at' => $now, 'updated_at' => $now,
                            ]);
                            DB::table('delivery_logs')->insert([
                                'delivery_key' => (string) Str::ulid(), 'notification_id' => $existing->notification_key,
                                'organization_id' => $task->organization_id, 'channel' => 'inbox',
                                'status' => 'delivered', 'attempt_number' => DB::table('delivery_logs')
                                    ->where('notification_id', $existing->notification_key)->count() + 1,
                                'attempted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                            ]);
                            $pushPayload = [
                                'key' => $existing->notification_key,
                                'organization_id' => $task->organization_id,
                                'recipient_id' => $employee->id,
                                'title' => $task->title,
                                'body' => 'Assigned work is due. Review the task and update its status.',
                                'task_id' => $task->id,
                            ];

                            return 1;
                        }
                        $key = (string) Str::ulid();
                        DB::table('notifications')->insert([
                            'notification_key' => $key, 'organization_id' => $task->organization_id,
                            'branch_id' => $task->branch_id, 'recipient_employee_id' => $employee->id,
                            'category' => 'assignment', 'title' => $task->title,
                            'body' => 'Assigned work is due. Review the task and update its status.',
                            'action_url' => '/#communications/work', 'status' => 'delivered',
                            'delivered_at' => $now, 'scheduled_for' => $scheduledFor,
                            'related_type' => 'task', 'related_id' => $task->id,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                        DB::table('delivery_logs')->insert([
                            'delivery_key' => (string) Str::ulid(), 'notification_id' => $key,
                            'organization_id' => $task->organization_id, 'channel' => 'inbox',
                            'status' => 'delivered', 'attempt_number' => 1, 'attempted_at' => $now,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $pushPayload = [
                            'key' => $key,
                            'organization_id' => $task->organization_id,
                            'recipient_id' => $employee->id,
                            'title' => $task->title,
                            'body' => 'Assigned work is due. Review the task and update its status.',
                            'task_id' => $task->id,
                        ];

                        return 1;
                    }, 3);
                    if ($pushPayload !== null) {
                        app(FcmService::class)->dispatchNotification(
                            $pushPayload['key'],
                            $pushPayload['organization_id'],
                            $pushPayload['recipient_id'],
                            $pushPayload['title'],
                            $pushPayload['body'],
                            '/#communications/work',
                            ['category' => 'assignment', 'task_id' => $pushPayload['task_id']],
                        );
                    }
                }
            });

        return $sent;
    }
}
