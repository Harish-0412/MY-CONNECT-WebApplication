<?php

namespace Tests\Feature;

use App\Jobs\ProcessNotificationRetries;
use App\Models\User;
use App\Workflow\EscalationEngine;
use App\Workflow\LegacyScheduleBackfill;
use App\Workflow\RetryPolicy;
use App\Workflow\ScheduleService;
use App\Workflow\Tier4Proof;
use App\Workflow\WorkerStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WorkflowAutomationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        DB::table('users')->update(['email_verified_at' => now(), 'mfa_confirmed_at' => now()]);
        config(['identity.require_mfa' => false]);
    }

    private function signIn(string $employee): void
    {
        $user = User::where('email', $employee.'@example.test')->firstOrFail();
        $this->actingAs($user)->withHeader('Origin', 'http://localhost')
            ->withSession(['identity.version' => $user->session_version, 'identity.mfa' => true]);
    }

    private function employee(string $id): object
    {
        return DB::table('employees')->where('id', $id)->first(['id', 'organization_id', 'branch_id', 'role']);
    }

    private function makeNotification(string $recipient, array $overrides = []): string
    {
        $emp = $this->employee($recipient);
        $key = (string) Str::ulid();
        $now = now('UTC');
        DB::table('notifications')->insert(array_merge([
            'notification_key' => $key,
            'organization_id' => $emp->organization_id,
            'branch_id' => $emp->branch_id,
            'recipient_employee_id' => $emp->id,
            'category' => 'crm',
            'title' => 'Follow up the lead',
            'body' => 'Call the lead today.',
            'status' => 'delivered',
            'delivered_at' => $now->copy()->subMinutes(5),
            'retry_attempts' => 0,
            'max_retries' => 3,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));

        return $key;
    }

    public function test_inbox_is_recipient_only_and_supports_read_acknowledge_cancel(): void
    {
        $key = $this->makeNotification('neha');

        $this->signIn('neha');
        $this->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $key);
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()
            ->assertJsonPath('data.unread_count', 1);
        $this->getJson("/api/v1/notifications/{$key}")->assertOk()
            ->assertJsonPath('data.id', $key);
        $this->patchJson("/api/v1/notifications/{$key}/read")->assertOk();
        $this->assertSame('read', DB::table('notifications')->where('notification_key', $key)->value('status'));
        $this->patchJson("/api/v1/notifications/{$key}/acknowledge")->assertOk();
        $this->assertSame('acknowledged', DB::table('notifications')->where('notification_key', $key)->value('status'));

        $this->signIn('rohan');
        $this->getJson("/api/v1/notifications/{$key}")->assertNotFound();
    }

    public function test_delivery_status_returns_attempt_history(): void
    {
        $key = $this->makeNotification('neha');
        $emp = $this->employee('neha');
        DB::table('delivery_logs')->insert([
            'delivery_key' => (string) Str::ulid(),
            'notification_id' => $key,
            'organization_id' => $emp->organization_id,
            'channel' => 'inbox',
            'status' => 'delivered',
            'attempt_number' => 1,
            'attempted_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $this->signIn('neha');
        $this->getJson("/api/v1/notifications/{$key}/delivery-status")->assertOk()
            ->assertJsonPath('data.0.attempt_number', 1)
            ->assertJsonPath('data.0.status', 'delivered');
    }

    public function test_supervisor_override_can_view_and_cancel_in_scope(): void
    {
        $key = $this->makeNotification('neha');

        $this->signIn('mira'); // branch_admin, same branch as neha
        $this->getJson("/api/v1/notifications/{$key}")->assertOk();
        $this->postJson("/api/v1/notifications/{$key}/cancel", ['reason' => 'Duplicate reminder.'])->assertOk();
        $this->assertSame('cancelled', DB::table('notifications')->where('notification_key', $key)->value('status'));
    }

    public function test_recipient_without_override_cannot_cancel_delivered(): void
    {
        $key = $this->makeNotification('neha');

        $this->signIn('neha');
        $this->postJson("/api/v1/notifications/{$key}/cancel", ['reason' => 'No longer needed.'])
            ->assertStatus(422);
    }

    public function test_schedule_create_show_calendar_and_upcoming_are_scoped(): void
    {
        $payload = [
            'title' => 'Daily lead reminder',
            'recipient_employee_id' => 'neha',
            'schedule_type' => 'daily',
            'starts_at' => now('UTC')->addHour()->toISOString(),
            'ends_at' => now('UTC')->addDays(7)->toISOString(),
            'notification_category' => 'crm',
            'notification_template' => ['title' => 'Call leads', 'body' => 'Call all new leads.'],
            'retry_policy' => [
                'max_attempts' => 4,
                'backoff_type' => 'exponential',
                'initial_delay_seconds' => 60,
                'max_delay_seconds' => 3600,
                'jitter_percent' => 10,
                'retry_on_statuses' => ['failed', 'timeout'],
            ],
            'escalation_rules' => [
                'after_minutes' => 60,
                'levels' => [
                    ['role' => 'team_leader', 'delay_minutes' => 60],
                    ['role' => 'branch_admin', 'delay_minutes' => 120],
                ],
            ],
        ];

        $this->signIn('mira');
        $created = $this->postJson('/api/v1/schedules', $payload)->assertCreated()->json('data');
        $this->assertSame('Daily lead reminder', $created['title']);
        $this->assertSame(4, $created['retry_policy']['max_attempts']);

        $this->getJson("/api/v1/schedules/{$created['id']}")->assertOk()
            ->assertJsonPath('data.id', $created['id']);
        $this->getJson('/api/v1/schedules/calendar')->assertOk()
            ->assertJsonPath('data.0.schedule_id', $created['id']);
        $this->getJson('/api/v1/schedules/upcoming?hours=48')->assertOk()
            ->assertJsonPath('data.0.id', $created['id']);

        $this->patchJson("/api/v1/schedules/{$created['id']}", ['status' => 'paused'])->assertOk()
            ->assertJsonPath('data.status', 'paused');
    }

    public function test_employee_cannot_create_schedule_and_schedule_isolated_by_branch(): void
    {
        $payload = [
            'title' => 'Employee schedule',
            'recipient_employee_id' => 'neha',
            'schedule_type' => 'one_time',
            'starts_at' => now('UTC')->addHour()->toISOString(),
            'notification_category' => 'crm',
            'notification_template' => ['title' => 'Follow up', 'body' => 'Call the lead.'],
            'retry_policy' => [
                'max_attempts' => 3, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60,
            ],
        ];
        $this->signIn('neha');
        $this->postJson('/api/v1/schedules', $payload)->assertForbidden();

        $this->signIn('mira');
        $created = $this->postJson('/api/v1/schedules', $payload)->assertCreated()->json('data');
        $kabirBranch = $this->employee('kabir')->branch_id;
        $this->assertNotSame($kabirBranch, $created['branch_id']);

        $this->signIn('kabir');
        $this->getJson("/api/v1/schedules/{$created['id']}")->assertNotFound();
    }

    public function test_due_schedule_delivers_once_and_advances_in_organization_time_zone(): void
    {
        $this->signIn('mira');
        $start = now('UTC')->subMinute();
        $created = $this->postJson('/api/v1/schedules', [
            'title' => 'Daily work',
            'recipient_employee_id' => 'neha',
            'schedule_type' => 'daily',
            'starts_at' => $start->toISOString(),
            'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review queue', 'body' => 'Review your assigned work.'],
            'retry_policy' => [
                'max_attempts' => 3,
                'backoff_type' => 'exponential',
                'initial_delay_seconds' => 60,
            ],
        ])->assertCreated()->json('data');

        $service = app(ScheduleService::class);
        $this->assertSame(1, $service->deliverDue());
        $this->assertSame(0, $service->deliverDue());
        $notification = DB::table('notifications')->where('related_id', $created['id'])->first();
        $this->assertSame('neha', $notification->recipient_employee_id);
        $this->assertSame('delivered', $notification->status);
        $this->assertSame(1, DB::table('delivery_logs')->where('notification_id', $notification->notification_key)->count());
        $this->assertSame(1, DB::table('notifications')->where('related_id', $created['id'])->count());
        $this->assertNotNull(DB::table('reminder_schedules')->where('schedule_key', $created['id'])->value('next_run_at'));
    }

    public function test_schedule_rejects_recipient_outside_manager_scope(): void
    {
        $this->signIn('mira');
        $this->postJson('/api/v1/schedules', [
            'title' => 'Wrong branch',
            'recipient_employee_id' => 'kabir',
            'schedule_type' => 'one_time',
            'starts_at' => now('UTC')->addHour()->toISOString(),
            'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review work.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ])->assertUnprocessable()->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonPath('error.fields.recipient_employee_id.0', 'Choose an active employee in your scope.');
    }

    public function test_one_time_schedule_completes_and_offboarded_recipient_pauses_delivery(): void
    {
        $this->signIn('mira');
        $payload = [
            'title' => 'One time work',
            'recipient_employee_id' => 'neha',
            'schedule_type' => 'one_time',
            'starts_at' => now('UTC')->subMinute()->toISOString(),
            'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review assigned work.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ];
        $service = app(ScheduleService::class);
        $first = $this->postJson('/api/v1/schedules', $payload)->assertCreated()->json('data');
        $this->assertSame(1, $service->deliverDue());
        $this->assertSame('completed', DB::table('reminder_schedules')->where('schedule_key', $first['id'])->value('status'));

        $second = $this->postJson('/api/v1/schedules', $payload)->assertCreated()->json('data');
        DB::table('employees')->where('id', 'neha')->update(['active' => false]);
        $this->assertSame(0, $service->deliverDue());
        $this->assertSame('paused', DB::table('reminder_schedules')->where('schedule_key', $second['id'])->value('status'));
        $this->assertSame(0, DB::table('notifications')->where('related_id', $second['id'])->count());
    }

    public function test_month_end_recurrence_keeps_original_day(): void
    {
        $this->signIn('mira');
        $schedule = $this->postJson('/api/v1/schedules', [
            'title' => 'Month end', 'recipient_employee_id' => 'neha', 'schedule_type' => 'monthly',
            'starts_at' => '2025-01-31T04:00:00Z', 'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review monthly work.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ])->assertCreated()->json('data');
        $service = app(ScheduleService::class);
        $this->assertSame(1, $service->deliverDue());
        $this->assertSame('2025-02-28 04:00:00', DB::table('reminder_schedules')->where('schedule_key', $schedule['id'])->value('next_run_at'));
        $this->assertSame(1, $service->deliverDue());
        $this->assertSame('2025-03-31 04:00:00', DB::table('reminder_schedules')->where('schedule_key', $schedule['id'])->value('next_run_at'));
    }

    public function test_calendar_expands_occurrences_and_matches_inbox_delivery(): void
    {
        $this->signIn('mira');
        $schedule = $this->postJson('/api/v1/schedules', [
            'title' => 'Monthly review', 'recipient_employee_id' => 'neha', 'schedule_type' => 'monthly',
            'starts_at' => '2026-01-31T04:00:00Z', 'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review monthly work.'],
            'retry_policy' => ['max_attempts' => 1, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ])->assertCreated()->json('data.id');
        $calendar = $this->getJson('/api/v1/schedules/calendar?start=2026-01-01T00:00:00Z&end=2026-03-01T00:00:00Z')
            ->assertOk()->json('data');
        $this->assertCount(2, $calendar);
        $this->assertSame([$schedule, $schedule], array_column($calendar, 'schedule_id'));
        $this->assertSame(['2026-01-31T04:00:00+00:00', '2026-02-28T04:00:00+00:00'], array_column($calendar, 'start'));
        $this->assertSame(['planned', 'planned'], array_column(array_column($calendar, 'resource'), 'delivery'));
        app(ScheduleService::class)->deliverDue($schedule);
        $calendar = $this->getJson('/api/v1/schedules/calendar?start=2026-01-01T00:00:00Z&end=2026-03-01T00:00:00Z')
            ->assertOk()->json('data');
        $this->assertSame(['delivered', 'planned'], array_column(array_column($calendar, 'resource'), 'delivery'));
        $this->getJson('/api/v1/schedules/calendar?start=2026-01-01T00:00:00Z&end=2026-05-01T00:00:00Z')
            ->assertUnprocessable();
    }

    public function test_calendar_expansion_preserves_dst_wall_time(): void
    {
        DB::table('organizations')->where('id', $this->employee('neha')->organization_id)
            ->update(['timezone' => 'America/New_York']);
        $this->signIn('mira');
        $this->postJson('/api/v1/schedules', [
            'title' => 'Morning review', 'recipient_employee_id' => 'neha', 'schedule_type' => 'daily',
            'starts_at' => '2025-03-08T14:30:00Z', 'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review morning work.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ])->assertCreated();
        $events = $this->getJson('/api/v1/schedules/calendar?start=2025-03-08T00:00:00Z&end=2025-03-11T00:00:00Z')
            ->assertOk()->json('data');
        $this->assertSame(['2025-03-08T14:30:00+00:00', '2025-03-09T13:30:00+00:00',
            '2025-03-10T13:30:00+00:00'], array_column($events, 'start'));
    }

    public function test_delivery_monitoring_recovery_and_worker_status_are_scoped(): void
    {
        $key = $this->makeNotification('neha', [
            'status' => 'failed', 'delivered_at' => null, 'retry_attempts' => 3, 'max_retries' => 3,
        ]);
        $this->signIn('mira');
        $schedule = $this->postJson('/api/v1/schedules', [
            'title' => 'Late reminder', 'recipient_employee_id' => 'neha', 'schedule_type' => 'one_time',
            'starts_at' => now('UTC')->subMinutes(10)->toISOString(), 'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review assigned work.'],
            'retry_policy' => ['max_attempts' => 1, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ])->assertCreated()->json('data.id');
        $this->getJson('/api/v1/workflow/delivery-status')->assertOk()
            ->assertJsonPath('data.counts.failed_notifications', 1)
            ->assertJsonPath('data.counts.stalled_schedules', 1);
        $this->postJson('/api/v1/workflow/delivery-recovery', [
            'kind' => 'notification', 'id' => $key, 'reason' => 'Worker retry stopped unexpectedly',
        ])->assertOk()->assertJsonPath('data.status', 'retry_queued');
        app(ProcessNotificationRetries::class)->handle();
        $this->assertSame('delivered', DB::table('notifications')->where('notification_key', $key)->value('status'));
        $this->assertSame(1, DB::table('delivery_logs')->where('notification_id', $key)->count());
        $this->postJson('/api/v1/workflow/delivery-recovery', [
            'kind' => 'schedule', 'id' => $schedule, 'reason' => 'Schedule worker missed its run',
        ])->assertOk()->assertJsonPath('data.status', 'delivered');
        $this->assertSame(1, DB::table('notifications')->where('related_id', $schedule)->count());
        $this->getJson('/api/v1/workflow/delivery-status')->assertOk()
            ->assertJsonPath('data.counts.failed_notifications', 0)
            ->assertJsonPath('data.counts.stalled_schedules', 0)
            ->assertJsonPath('data.workers.0.job', 'notifications-retry');
        $this->assertSame(2, DB::table('privileged_audit')->where('action', 'like', '%.recovery_requested')->count());

        $this->signIn('kabir');
        $this->getJson('/api/v1/workflow/delivery-status')->assertOk()
            ->assertJsonPath('data.counts.failed_notifications', 0);
        $this->postJson('/api/v1/workflow/delivery-recovery', [
            'kind' => 'notification', 'id' => $key, 'reason' => 'Trying another branch',
        ])->assertNotFound();
    }

    public function test_consistency_report_detects_sla_and_inbox_drift(): void
    {
        $employee = $this->employee('neha');
        $task = (string) Str::ulid();
        DB::table('tasks')->insert([
            'id' => $task, 'organization_id' => $employee->organization_id, 'branch_id' => $employee->branch_id,
            'assigned_employee_id' => 'neha', 'kind' => 'follow_up', 'title' => 'Review call',
            'status' => 'completed', 'due_at' => now('UTC')->addHour(), 'sla_due_at' => now('UTC')->subHour(),
            'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
        $this->makeNotification('neha', ['related_type' => 'task', 'related_id' => $task]);
        $this->signIn('mira');
        $this->getJson('/api/v1/workflow/delivery-status')->assertOk()
            ->assertJsonPath('data.consistency.sla_before_due', 1)
            ->assertJsonPath('data.consistency.stale_task_reminders', 1)
            ->assertJsonPath('data.consistency.inbox_without_delivery_log', 1);
    }

    public function test_staging_proof_rejects_fixture_and_records_only_live_evidence(): void
    {
        $this->signIn('anika');
        $this->getJson('/api/v1/workflow/release-proof')->assertOk()
            ->assertJsonPath('data.environment', 'testing');
        $this->postJson('/api/v1/workflow/release-proof')->assertUnprocessable();
        config(['app.env' => 'staging']);
        $this->postJson('/api/v1/workflow/release-proof')->assertUnprocessable();
        DB::table('organizations')->insert(['id' => 'real-staging-org', 'name' => 'Staging organization', 'timezone' => 'Asia/Kolkata']);
        $actor = (object) ['organization_id' => 'real-staging-org', 'id' => 'proof-operator', 'role' => 'super_admin', 'branch_id' => null];
        $run = app(Tier4Proof::class)->run($actor);
        $this->assertSame('blocked', $run['status']);
        $this->assertFalse($run['checks'][0]['passed']);
        $this->assertSame($run['id'], app(Tier4Proof::class)->latest($actor)['latest_run']['id']);
    }

    public function test_worker_failure_and_recovery_are_visible_without_error_details(): void
    {
        WorkerStatus::started('schedules-deliver');
        WorkerStatus::failed('schedules-deliver', new \RuntimeException('private provider response'));
        $this->signIn('mira');
        $this->getJson('/api/v1/workflow/delivery-status')->assertOk()
            ->assertJsonPath('data.workers.0.failure_count', 1)
            ->assertJsonPath('data.workers.0.last_error_type', \RuntimeException::class)
            ->assertDontSee('private provider response');
        WorkerStatus::completed('schedules-deliver');
        $this->assertNotNull(DB::table('workflow_worker_status')->where('job', 'schedules-deliver')->value('last_completed_at'));
    }

    public function test_daily_recurrence_preserves_local_time_across_daylight_saving_change(): void
    {
        DB::table('organizations')->where('id', $this->employee('neha')->organization_id)->update(['timezone' => 'America/New_York']);
        $this->signIn('mira');
        $schedule = $this->postJson('/api/v1/schedules', [
            'title' => 'Morning review', 'recipient_employee_id' => 'neha', 'schedule_type' => 'daily',
            'starts_at' => '2025-03-08T14:30:00Z', 'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review morning work.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ])->assertCreated()->json('data');
        $this->assertSame('America/New_York', $schedule['timezone']);
        $this->assertSame(1, app(ScheduleService::class)->deliverDue());
        $this->assertSame('2025-03-09 13:30:00', DB::table('reminder_schedules')->where('schedule_key', $schedule['id'])->value('next_run_at'));
    }

    public function test_recurrence_uses_first_valid_local_time_at_dst_gap_and_keeps_fall_wall_time(): void
    {
        DB::table('organizations')->where('id', $this->employee('neha')->organization_id)->update(['timezone' => 'America/New_York']);
        $this->signIn('mira');
        $payload = [
            'title' => 'Local reminder', 'recipient_employee_id' => 'neha', 'schedule_type' => 'daily',
            'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review work.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ];
        $spring = $this->postJson('/api/v1/schedules', $payload + ['starts_at' => '2025-03-08T07:30:00Z'])
            ->assertCreated()->json('data.id');
        $service = app(ScheduleService::class);
        $this->assertSame(1, $service->deliverDue());
        $this->assertSame('2025-03-09 07:30:00', DB::table('reminder_schedules')->where('schedule_key', $spring)->value('next_run_at'));
        $this->assertSame(1, $service->deliverDue());
        $this->assertSame('2025-03-10 06:30:00', DB::table('reminder_schedules')->where('schedule_key', $spring)->value('next_run_at'));

        $fall = $this->postJson('/api/v1/schedules', $payload + ['starts_at' => '2025-11-01T13:30:00Z'])
            ->assertCreated()->json('data.id');
        $service->deliverDue();
        $this->assertSame('2025-11-02 14:30:00', DB::table('reminder_schedules')->where('schedule_key', $fall)->value('next_run_at'));
    }

    public function test_legacy_schedule_requires_repair_before_resuming(): void
    {
        $this->signIn('mira');
        $schedule = $this->postJson('/api/v1/schedules', [
            'title' => 'Legacy review', 'recipient_employee_id' => 'neha', 'schedule_type' => 'one_time',
            'starts_at' => now('UTC')->addHour()->toISOString(), 'notification_category' => 'crm',
            'notification_template' => ['title' => 'Review', 'body' => 'Review work.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
        ])->assertCreated()->json('data');
        DB::table('reminder_schedules')->where('schedule_key', $schedule['id'])->update([
            'recipient_employee_id' => null, 'next_run_at' => null, 'timezone' => null, 'status' => 'active',
        ]);
        $this->assertSame(1, app(LegacyScheduleBackfill::class)->run());
        $legacy = DB::table('reminder_schedules')->where('schedule_key', $schedule['id'])->first();
        $this->assertSame('paused', $legacy->status);
        $this->assertNull($legacy->next_run_at);
        $this->assertSame('Asia/Kolkata', $legacy->timezone);
        $this->patchJson('/api/v1/schedules/'.$schedule['id'], ['status' => 'active'])->assertUnprocessable();
        $this->patchJson('/api/v1/schedules/'.$schedule['id'], [
            'recipient_employee_id' => 'neha', 'starts_at' => now('UTC')->addHours(2)->toISOString(), 'status' => 'active',
        ])->assertOk()->assertJsonPath('data.recipient_employee_id', 'neha')->assertJsonPath('data.status', 'active');
    }

    public function test_retry_policy_sequences_match_backoff_type(): void
    {
        $exponential = RetryPolicy::describePolicy([
            'max_attempts' => 4, 'backoff_type' => 'exponential',
            'initial_delay_seconds' => 60, 'max_delay_seconds' => 3600, 'jitter_percent' => 0,
        ]);
        $this->assertSame([60, 120, 240, 480], $exponential['delays_sequence_seconds'],
            'exponential backoff: attempt 1 is 60s, 2 is 120s, 3 is 240s, 4 is 480s');

        $linear = RetryPolicy::describePolicy([
            'max_attempts' => 3, 'backoff_type' => 'linear',
            'initial_delay_seconds' => 60, 'jitter_percent' => 0,
        ]);
        $this->assertSame([60, 120, 180], $linear['delays_sequence_seconds'],
            'linear backoff: i=1 => 60, i=2 => 120, i=3 => 180');

        $capped = RetryPolicy::describePolicy([
            'max_attempts' => 4, 'backoff_type' => 'exponential',
            'initial_delay_seconds' => 60, 'max_delay_seconds' => 100, 'jitter_percent' => 0,
        ]);
        $this->assertSame([60, 100, 100, 100], $capped['delays_sequence_seconds'],
            'exponential capped: first 3 attempts clamped to 100s');

        $this->assertTrue(RetryPolicy::shouldRetry(
            ['max_attempts' => 3, 'retry_on_statuses' => ['failed']], 'failed', 1
        ));
        $this->assertFalse(RetryPolicy::shouldRetry(
            ['max_attempts' => 3, 'retry_on_statuses' => ['failed']], 'failed', 3
        ));
        $this->assertFalse(RetryPolicy::shouldRetry(
            ['max_attempts' => 3, 'retry_on_statuses' => ['failed']], 'delivered', 1
        ));

        $result = RetryPolicy::describePolicy([
            'max_attempts' => 3, 'backoff_type' => 'exponential', 'initial_delay_seconds' => 60,
        ]);
        $this->assertStringContainsString('exponential', $result['backoff_type']);
        $this->assertSame(3, $result['max_attempts']);
        $this->assertSame(60, $result['initial_delay_seconds']);
    }

    public function test_escalation_creates_event_and_escalated_notification(): void
    {
        $this->signIn('mira');
        $schedule = $this->postJson('/api/v1/schedules', [
            'title' => 'Escalation rule',
            'recipient_employee_id' => 'neha',
            'schedule_type' => 'one_time',
            'starts_at' => now('UTC')->addHour()->toISOString(),
            'notification_category' => 'crm',
            'notification_template' => ['title' => 'Follow up', 'body' => 'Call the lead.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
            'escalation_rules' => ['after_minutes' => 60, 'levels' => [
                ['role' => 'branch_admin', 'delay_minutes' => 120],
            ]],
        ])->assertCreated()->json('data');
        $key = $this->makeNotification('neha', [
            'delivered_at' => now('UTC')->subMinutes(180),
            'related_type' => 'schedule',
            'related_id' => $schedule['id'],
        ]);

        $count = (new EscalationEngine)->processEscalations();
        $this->assertSame(1, $count);
        $this->assertSame('escalated', DB::table('notifications')->where('notification_key', $key)->value('status'));
        $this->assertSame(1, DB::table('escalation_events')->where('notification_id', $key)->count());

        $event = DB::table('escalation_events')->where('notification_id', $key)->first();
        $this->assertSame('branch_admin', $event->escalation_level);
        $this->assertNotEmpty(DB::table('notifications')
            ->where('recipient_employee_id', $event->to_employee_id)
            ->where('status', 'delivered')
            ->first());
    }

    public function test_escalation_advances_configured_supervisors_in_order_without_duplicates(): void
    {
        $this->signIn('mira');
        $schedule = $this->postJson('/api/v1/schedules', [
            'title' => 'Two level escalation',
            'recipient_employee_id' => 'neha',
            'schedule_type' => 'one_time',
            'starts_at' => now('UTC')->addHour()->toISOString(),
            'notification_category' => 'crm',
            'notification_template' => ['title' => 'Follow up', 'body' => 'Call the lead.'],
            'retry_policy' => ['max_attempts' => 0, 'backoff_type' => 'fixed', 'initial_delay_seconds' => 60],
            'escalation_rules' => ['after_minutes' => 60, 'levels' => [
                ['role' => 'team_leader', 'delay_minutes' => 60],
                ['role' => 'branch_admin', 'delay_minutes' => 120],
            ]],
        ])->assertCreated()->json('data');
        $key = $this->makeNotification('neha', [
            'delivered_at' => now('UTC')->subMinutes(180),
            'related_type' => 'schedule',
            'related_id' => $schedule['id'],
        ]);

        $engine = new EscalationEngine;
        $this->assertSame(1, $engine->processEscalations());
        $this->assertSame('team_leader', DB::table('escalation_events')->where('notification_id', $key)->first()->escalation_level);
        $this->assertSame(1, $engine->processEscalations());
        $this->assertSame(['team_leader', 'branch_admin'], DB::table('escalation_events')
            ->where('notification_id', $key)->orderBy('id')->pluck('escalation_level')->all());
        $this->assertSame(0, $engine->processEscalations());
    }
}
