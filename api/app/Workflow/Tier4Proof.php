<?php

namespace App\Workflow;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class Tier4Proof
{
    public function __construct(private DeliveryOperations $operations) {}

    public function latest(stdClass $actor): array
    {
        $row = DB::table('tier4_proof_runs')->where('organization_id', $actor->organization_id)
            ->orderByDesc('checked_at')->first();

        return ['environment' => config('app.env'), 'latest_run' => $row ? $this->present($row) : null];
    }

    public function run(stdClass $actor): array
    {
        if (config('app.env') !== 'staging') {
            throw ValidationException::withMessages(['environment' => 'Run Tier 4 proof only in staging.']);
        }
        $fixture = json_decode(file_get_contents(base_path('../fixtures/phase0.json')), true, flags: JSON_THROW_ON_ERROR);
        if ($actor->organization_id === $fixture['organization']['id']) {
            throw ValidationException::withMessages(['organization' => 'The Phase 0 fixture cannot be used for release proof.']);
        }
        $since = now('UTC')->subDay();
        $operations = $this->operations->status($actor);
        $readiness = DB::table('readiness_runs')->where('organization_id', $actor->organization_id)
            ->orderByDesc('id')->first(['status', 'environment', 'finished_at']);
        $readinessReady = $readiness?->status === 'ready' && $readiness->environment === 'staging'
            && $readiness->finished_at && Carbon::parse($readiness->finished_at, 'UTC')->greaterThanOrEqualTo($since);
        $workerNames = ['schedules-deliver', 'tasks-remind', 'notifications-retry', 'notifications-escalate'];
        $workers = collect($operations['workers'])->keyBy('job');
        $workersReady = collect($workerNames)->every(function (string $name) use ($workers): bool {
            $worker = $workers->get($name);

            return $worker && $worker['last_completed_at']
                && Carbon::parse($worker['last_completed_at'], 'UTC')->greaterThanOrEqualTo(now('UTC')->subMinutes(10))
                && (! $worker['last_failed_at'] || Carbon::parse($worker['last_completed_at'], 'UTC')
                    ->greaterThan(Carbon::parse($worker['last_failed_at'], 'UTC')));
        });
        $scheduleDeliveries = DB::table('notifications as n')->join('delivery_logs as d', 'd.notification_id', '=', 'n.notification_key')
            ->where('n.organization_id', $actor->organization_id)->where('n.related_type', 'schedule')
            ->where('d.channel', 'inbox')->where('d.status', 'delivered')->where('d.attempted_at', '>=', $since)
            ->distinct()->count('n.notification_key');
        $taskDeliveries = DB::table('notifications as n')->join('delivery_logs as d', 'd.notification_id', '=', 'n.notification_key')
            ->join('tasks as t', 't.id', '=', 'n.related_id')
            ->where('n.organization_id', $actor->organization_id)->where('n.related_type', 'task')
            ->whereNotNull('t.sla_due_at')->where('d.channel', 'inbox')->where('d.status', 'delivered')
            ->where('d.attempted_at', '>=', $since)->distinct()->count('n.notification_key');
        $crmAssigned = DB::table('tasks as t')->join('crm_leads as l', 'l.id', '=', 't.lead_id')
            ->where('t.organization_id', $actor->organization_id)->where('t.kind', 'lead_follow_up')
            ->whereNotNull('t.assigned_employee_id')->count();
        $callingDelivered = DB::table('tasks as t')->join('notifications as n', 'n.related_id', '=', 't.id')
            ->join('delivery_logs as d', 'd.notification_id', '=', 'n.notification_key')
            ->where('t.organization_id', $actor->organization_id)->whereIn('t.kind', ['follow_up', 'missed_call_callback'])
            ->where('n.related_type', 'task')->whereNotNull('t.sla_due_at')->where('d.channel', 'inbox')
            ->where('d.status', 'delivered')->where('d.attempted_at', '>=', $since)
            ->distinct()->count('t.id');
        $policyCount = DB::table('workflow_task_policies')->where('organization_id', $actor->organization_id)->count();
        $issues = array_sum($operations['counts']) + array_sum($operations['consistency']);
        $checks = [
            ['name' => 'staging_readiness', 'passed' => $readinessReady,
                'observed' => $readinessReady ? 'ready' : ($readiness?->status ?? 'no_run')],
            ['name' => 'worker_runs', 'passed' => $workersReady, 'observed' => $workersReady ? 'recent' : 'missing_or_failed'],
            ['name' => 'schedule_to_inbox', 'passed' => $scheduleDeliveries > 0, 'observed' => $scheduleDeliveries],
            ['name' => 'sla_task_to_inbox', 'passed' => $taskDeliveries > 0, 'observed' => $taskDeliveries],
            ['name' => 'crm_assigned_work', 'passed' => $crmAssigned > 0, 'observed' => $crmAssigned],
            ['name' => 'calling_task_to_inbox', 'passed' => $callingDelivered > 0, 'observed' => $callingDelivered],
            ['name' => 'saved_assignment_rules', 'passed' => $policyCount > 0, 'observed' => $policyCount],
            ['name' => 'delivery_consistency', 'passed' => $issues === 0, 'observed' => $issues],
        ];
        $id = (string) Str::ulid();
        DB::table('tier4_proof_runs')->insert([
            'id' => $id, 'organization_id' => $actor->organization_id, 'actor_employee_id' => $actor->id,
            'environment' => 'staging', 'status' => collect($checks)->every(fn (array $check) => $check['passed']) ? 'ready' : 'blocked',
            'checks' => json_encode($checks, JSON_THROW_ON_ERROR), 'checked_at' => now('UTC'),
        ]);

        return $this->present(DB::table('tier4_proof_runs')->where('id', $id)->first());
    }

    private function present(stdClass $row): array
    {
        return ['id' => $row->id, 'environment' => $row->environment, 'status' => $row->status,
            'checks' => json_decode($row->checks, true), 'checked_at' => $row->checked_at];
    }
}
