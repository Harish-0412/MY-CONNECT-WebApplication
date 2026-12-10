<?php

namespace Tests\Feature;

use App\Models\User;
use App\Workflow\TaskPolicy;
use App\Workflow\TaskWorkflow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WorkflowTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config(['identity.require_mfa' => false, 'crm.index_key' => base64_encode(random_bytes(32))]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function lead(): string
    {
        return $this->postJson('/api/v1/crm/leads', [
            'request_id' => (string) Str::uuid(), 'title' => 'Policy driven lead',
            'branch_id' => 'bengaluru', 'name' => 'Casey', 'phone' => '+1202555'.random_int(1000, 9999), 'country' => 'US',
        ])->assertCreated()->json('data.id');
    }

    public function test_policy_drives_round_robin_assignment_deadlines_and_one_reminder(): void
    {
        $this->signIn('mira');
        $this->putJson('/api/v1/workflow/policies', [
            'kind' => 'lead_follow_up', 'due_after_minutes' => 0, 'sla_after_minutes' => 45,
            'reminder_before_minutes' => 0, 'assignment_mode' => 'round_robin', 'reason' => 'Balance new lead work.',
        ])->assertOk()->assertJsonPath('data.branch_id', 'bengaluru');
        $this->assertSame('workflow_policy.created', DB::table('privileged_audit')->latest('id')->value('action'));

        $first = $this->lead();
        $second = $this->lead();
        $ownerOne = DB::table('crm_leads')->where('id', $first)->value('owner_id');
        $ownerTwo = DB::table('crm_leads')->where('id', $second)->value('owner_id');
        $this->assertNotNull($ownerOne);
        $this->assertNotSame($ownerOne, $ownerTwo);
        $task = DB::table('tasks')->where('lead_id', $first)->first();
        $this->assertSame($ownerOne, $task->assigned_employee_id);
        $this->assertSame(45, (int) CarbonImmutable::parse($task->due_at, 'UTC')->diffInMinutes(CarbonImmutable::parse($task->sla_due_at, 'UTC')));

        $workflow = app(TaskWorkflow::class);
        $this->assertSame(2, $workflow->sendDueReminders());
        $this->assertSame(0, $workflow->sendDueReminders());
        $this->assertSame(2, DB::table('notifications')->where('related_type', 'task')->count());

        $this->patchJson('/api/v1/telephony/tasks/'.$task->id, ['status' => 'completed'])->assertOk();
        $this->assertSame('cancelled', DB::table('notifications')->where('related_id', $task->id)->value('status'));
        $this->assertSame(0, $workflow->sendDueReminders());
    }

    public function test_branch_policy_and_work_queue_remain_scoped(): void
    {
        $this->signIn('mira');
        $this->putJson('/api/v1/workflow/policies', [
            'branch_id' => 'pune', 'kind' => 'lead_follow_up', 'due_after_minutes' => 5,
            'sla_after_minutes' => 30,
            'reason' => 'Scope test.',
        ])->assertForbidden();
        $this->putJson('/api/v1/workflow/policies', [
            'kind' => 'lead_follow_up', 'due_after_minutes' => 0,
            'sla_after_minutes' => 30, 'assignment_mode' => 'round_robin', 'reason' => 'Balance new lead work.',
        ])->assertOk();
        $lead = $this->lead();
        $this->getJson('/api/v1/workflow/tasks')->assertOk()->assertJsonPath('meta.total', 1);

        $this->signIn('kabir');
        $this->getJson('/api/v1/workflow/tasks')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/workflow/policies')->assertOk()->assertJsonCount(0, 'data');
        $this->assertNotNull(DB::table('tasks')->where('lead_id', $lead)->first());
    }

    public function test_reassignment_cancels_old_reminder_and_rescheduled_sla_uses_policy(): void
    {
        $this->signIn('mira');
        $this->putJson('/api/v1/workflow/policies', [
            'kind' => 'lead_follow_up', 'due_after_minutes' => 0,
            'sla_after_minutes' => 75, 'reminder_before_minutes' => 0,
            'assignment_mode' => 'round_robin',
            'reason' => 'Balance new lead work.',
        ])->assertOk();
        $task = DB::table('tasks')->where('lead_id', $this->lead())->first();
        $workflow = app(TaskWorkflow::class);
        $this->assertSame(1, $workflow->sendDueReminders());
        $newOwner = $task->assigned_employee_id === 'neha' ? 'rohan' : 'neha';
        $due = now('UTC')->addMinutes(10)->startOfSecond();
        $this->patchJson('/api/v1/telephony/tasks/'.$task->id, [
            'assigned_employee_id' => $newOwner, 'due_at' => $due->toISOString(),
        ])->assertOk()->assertJsonPath('data.assigned_employee_id', $newOwner);
        $this->assertSame('task.overridden', DB::table('privileged_audit')->latest('id')->value('action'));
        $this->assertSame('cancelled', DB::table('notifications')->where('related_id', $task->id)->value('status'));
        $fresh = DB::table('tasks')->where('id', $task->id)->first();
        $this->assertSame(75, (int) CarbonImmutable::parse($fresh->due_at, 'UTC')->diffInMinutes(CarbonImmutable::parse($fresh->sla_due_at, 'UTC')));
        $this->assertSame(0, $workflow->sendDueReminders());

        $this->patchJson('/api/v1/telephony/tasks/'.$task->id, ['due_at' => now('UTC')->subMinute()->toISOString()])->assertOk();
        $this->assertSame(1, $workflow->sendDueReminders());
        $this->assertSame($newOwner, DB::table('notifications')->where('related_id', $task->id)
            ->where('status', 'delivered')->value('recipient_employee_id'));
    }

    public function test_branch_rule_overrides_organization_rule_and_changes_are_audited(): void
    {
        $this->signIn('anika');
        $this->putJson('/api/v1/workflow/policies', [
            'kind' => 'follow_up', 'due_after_minutes' => 20, 'sla_after_minutes' => 90,
            'reason' => 'Organization callback standard.',
        ])->assertOk();
        $organization = DB::table('employees')->where('id', 'mira')->value('organization_id');
        $this->assertSame(20, app(TaskPolicy::class)->find($organization, 'bengaluru', 'follow_up')->due_after_minutes);

        $this->signIn('mira');
        $this->getJson('/api/v1/workflow/policies')->assertOk()->assertJsonCount(1, 'data');
        $this->putJson('/api/v1/workflow/policies', [
            'kind' => 'follow_up', 'due_after_minutes' => 5, 'sla_after_minutes' => 30,
            'reason' => 'Bengaluru callback capacity.',
        ])->assertOk();
        $this->assertSame(5, app(TaskPolicy::class)->find($organization, 'bengaluru', 'follow_up')->due_after_minutes);
        $this->assertSame(20, app(TaskPolicy::class)->find($organization, 'pune', 'follow_up')->due_after_minutes);
        $this->assertSame(2, DB::table('privileged_audit')->where('action', 'workflow_policy.created')->count());
    }

    public function test_existing_leads_enter_queue_when_first_rule_is_saved(): void
    {
        $this->signIn('mira');
        $lead = $this->lead();
        $this->assertSame(0, DB::table('tasks')->where('lead_id', $lead)->count());
        $this->putJson('/api/v1/workflow/policies', [
            'kind' => 'lead_follow_up', 'due_after_minutes' => 25,
            'sla_after_minutes' => 60, 'reason' => 'Bring existing lead work into the queue.',
        ])->assertOk();

        $workflow = app(TaskWorkflow::class);
        $workflow->backfillLeads(DB::table('employees')->where('id', 'mira')->value('organization_id'), 'bengaluru');
        $workflow->backfillLeads(DB::table('employees')->where('id', 'mira')->value('organization_id'), 'bengaluru');
        $this->assertSame(1, DB::table('tasks')->where('lead_id', $lead)->count());
        $this->assertSame(1, $this->getJson('/api/v1/workflow/tasks')->assertOk()->json('meta.total'));
    }
}
