<?php

namespace App\Workflow;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class ScheduleService
{
    public function paginate(stdClass $actor, int $page, int $perPage, ?string $status = null): array
    {
        $query = $this->scoped($actor);

        if ($status) {
            $query->where('status', $status);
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

    public function recipients(stdClass $actor): array
    {
        return DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')
            ->where('employees.organization_id', $actor->organization_id)->where('employees.active', true)
            ->when($actor->branch_id !== null, fn (Builder $q) => $q->where('employees.branch_id', $actor->branch_id))
            ->when($actor->team_id !== null, fn (Builder $q) => $q->where('employees.team_id', $actor->team_id))
            ->orderBy('users.name')->get(['employees.id', 'employees.branch_id', 'users.name'])
            ->map(fn (stdClass $row) => (array) $row)->all();
    }

    public function create(stdClass $actor, array $data): array
    {
        $branchId = $this->resolveBranch($actor, $data['branch_id'] ?? null);
        $recipient = DB::table('employees')->where('id', $data['recipient_employee_id'])
            ->where('organization_id', $actor->organization_id)->where('active', true)->first();
        if (! $recipient || ($branchId !== null && $recipient->branch_id !== $branchId)
            || ($actor->team_id !== null && $recipient->team_id !== $actor->team_id)) {
            throw ValidationException::withMessages(['recipient_employee_id' => 'Choose an active employee in your scope.']);
        }
        $key = (string) Str::ulid();
        $now = now('UTC');
        $startsAt = Carbon::parse($data['starts_at'])->setTimezone('UTC');
        $timezone = DB::table('organizations')->where('id', $actor->organization_id)->value('timezone');

        DB::table('reminder_schedules')->insert([
            'schedule_key' => $key,
            'organization_id' => $actor->organization_id,
            'branch_id' => $branchId,
            'recipient_employee_id' => $recipient->id,
            'timezone' => $timezone,
            'title' => $data['title'],
            'schedule_type' => $data['schedule_type'],
            'cron_expression' => $data['cron_expression'] ?? null,
            'starts_at' => $startsAt,
            'next_run_at' => $startsAt,
            'ends_at' => isset($data['ends_at']) ? Carbon::parse($data['ends_at'])->setTimezone('UTC') : null,
            'recurrence_rules' => isset($data['recurrence_rules']) ? json_encode($data['recurrence_rules']) : null,
            'notification_category' => $data['notification_category'],
            'notification_template' => isset($data['notification_template']) ? json_encode($data['notification_template']) : null,
            'status' => 'active',
            'retry_policy' => json_encode($data['retry_policy']),
            'escalation_rules' => isset($data['escalation_rules']) ? json_encode($data['escalation_rules']) : null,
            'created_by_employee_id' => $actor->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findForActor($key, $actor) ?? [];
    }

    public function findForActor(string $id, stdClass $actor): ?array
    {
        $row = $this->scoped($actor)->where('schedule_key', $id)->first();

        return $row ? $this->present($row) : null;
    }

    public function find(string $id, string $organizationId): ?array
    {
        $row = DB::table('reminder_schedules')
            ->where('schedule_key', $id)
            ->where('organization_id', $organizationId)
            ->first();

        return $row ? $this->present($row) : null;
    }

    public function updateForActor(string $id, stdClass $actor, array $data): ?array
    {
        return DB::transaction(function () use ($id, $actor, $data): ?array {
            $schedule = $this->scoped($actor)->where('schedule_key', $id)->lockForUpdate()->first();
            if (! $schedule) {
                return null;
            }
            $updates = ['updated_at' => now('UTC')];
            if (isset($data['title'])) {
                $updates['title'] = $data['title'];
            }
            if (isset($data['recipient_employee_id'])) {
                $recipient = DB::table('employees')->where('id', $data['recipient_employee_id'])
                    ->where('organization_id', $actor->organization_id)->where('active', true)->first();
                if (! $recipient || ($schedule->branch_id !== null && $recipient->branch_id !== $schedule->branch_id)
                    || ($actor->team_id !== null && $recipient->team_id !== $actor->team_id)) {
                    throw ValidationException::withMessages(['recipient_employee_id' => 'Choose an active employee in your scope.']);
                }
                $updates['recipient_employee_id'] = $recipient->id;
            }
            if (isset($data['notification_template'])) {
                $updates['notification_template'] = json_encode($data['notification_template']);
            }
            if (isset($data['starts_at'])) {
                $updates['starts_at'] = Carbon::parse($data['starts_at'])->setTimezone('UTC');
                $updates['next_run_at'] = $updates['starts_at'];
                $updates['last_run_at'] = null;
            }
            if (array_key_exists('ends_at', $data)) {
                $updates['ends_at'] = $data['ends_at'] ? Carbon::parse($data['ends_at'])->setTimezone('UTC') : null;
            }
            if (isset($data['status'])) {
                $updates['status'] = $data['status'];
                if ($data['status'] === 'active') {
                    $recipientId = $updates['recipient_employee_id'] ?? $schedule->recipient_employee_id;
                    $template = $updates['notification_template'] ?? $schedule->notification_template;
                    if (! $recipientId || ! $template) {
                        throw ValidationException::withMessages(['status' => 'Select a recipient and notification content before resuming.']);
                    }
                    if ($schedule->status === 'completed' && ! isset($data['starts_at'])) {
                        throw ValidationException::withMessages(['starts_at' => 'Choose a new start time to restart a completed schedule.']);
                    }
                    $updates['next_run_at'] ??= $schedule->next_run_at ?? $schedule->starts_at;
                }
            }
            DB::table('reminder_schedules')->where('schedule_key', $id)->update($updates);

            return $this->findForActor($id, $actor);
        }, 3);
    }

    public function calendarEvents(stdClass $actor, string $start, string $end): array
    {
        $startAt = CarbonImmutable::parse($start)->setTimezone('UTC');
        $endAt = CarbonImmutable::parse($end)->setTimezone('UTC');
        if ($endAt->lessThanOrEqualTo($startAt) || $startAt->diffInDays($endAt) > 62) {
            throw ValidationException::withMessages(['end' => 'Choose a window after the start and no longer than 62 days.']);
        }

        $events = [];
        $schedules = $this->scoped($actor)->where('starts_at', '<', $endAt)->where(function (Builder $query) use ($startAt): void {
            $query->whereNull('ends_at')->orWhere('ends_at', '>=', $startAt);
        })->orderBy('schedule_key')->get();
        foreach ($schedules as $schedule) {
            $occurrence = $this->firstOccurrenceNear($schedule, $startAt);
            while ($occurrence && $occurrence->lessThan($endAt)) {
                if ($schedule->ends_at && $occurrence->greaterThan(CarbonImmutable::parse($schedule->ends_at, 'UTC'))) {
                    break;
                }
                if ($occurrence->greaterThanOrEqualTo($startAt)) {
                    $delivered = DB::table('notifications')->where('organization_id', $actor->organization_id)
                        ->where('related_type', 'schedule')->where('related_id', $schedule->schedule_key)
                        ->where('scheduled_for', $occurrence)->exists();
                    if (! $delivered && in_array($schedule->status, ['paused', 'cancelled'], true)) {
                        $occurrence = $this->nextOccurrence($schedule, Carbon::instance($occurrence));

                        continue;
                    }
                    $events[] = [
                        'id' => $schedule->schedule_key.'@'.$occurrence->format('YmdHis'),
                        'schedule_id' => $schedule->schedule_key,
                        'title' => $schedule->title,
                        'start' => $occurrence->toIso8601String(),
                        'end' => $occurrence->toIso8601String(),
                        'allDay' => false,
                        'resource' => ['type' => $schedule->schedule_type, 'category' => $schedule->notification_category,
                            'timezone' => $schedule->timezone, 'delivery' => $delivered ? 'delivered' : 'planned'],
                    ];
                    if (count($events) > 500) {
                        throw ValidationException::withMessages(['end' => 'This window has more than 500 occurrences. Choose a shorter window.']);
                    }
                }
                $occurrence = $this->nextOccurrence($schedule, Carbon::instance($occurrence));
            }
        }
        usort($events, fn (array $a, array $b) => strcmp($a['start'], $b['start']) ?: strcmp($a['id'], $b['id']));

        return $events;
    }

    private function firstOccurrenceNear(stdClass $schedule, CarbonImmutable $start): ?CarbonImmutable
    {
        $anchor = CarbonImmutable::parse($schedule->starts_at, 'UTC');
        if ($anchor->greaterThanOrEqualTo($start) || $schedule->schedule_type === 'one_time') {
            return $anchor;
        }
        if (! $schedule->timezone || ! in_array($schedule->schedule_type, ['daily', 'weekly', 'monthly'], true)) {
            return null;
        }
        $localAnchor = $anchor->setTimezone($schedule->timezone);
        $localStart = $start->setTimezone($schedule->timezone);
        $days = (int) floor(max(0, $localAnchor->startOfDay()->diffInDays($localStart->startOfDay())));
        $index = match ($schedule->schedule_type) {
            'daily' => max(0, $days - 1),
            'weekly' => max(0, intdiv($days, 7) - 1),
            'monthly' => max(0, ($localStart->year - $localAnchor->year) * 12 + $localStart->month - $localAnchor->month - 1),
        };
        $candidate = match ($schedule->schedule_type) {
            'daily' => $localAnchor->addDays($index),
            'weekly' => $localAnchor->addWeeks($index),
            'monthly' => $localAnchor->addMonthsNoOverflow($index),
        };
        $candidate = $candidate->setTimezone('UTC');
        while ($candidate->lessThan($start)) {
            $next = $this->nextOccurrence($schedule, Carbon::instance($candidate));
            if (! $next) {
                return null;
            }
            $candidate = CarbonImmutable::instance($next);
        }

        return $candidate;
    }

    public function upcoming(stdClass $actor, int $hours): array
    {
        $now = now('UTC');

        return $this->scoped($actor)
            ->where('status', 'active')
            ->where('next_run_at', '>=', $now)
            ->where('next_run_at', '<=', (clone $now)->addHours($hours))
            ->orderBy('next_run_at')
            ->limit(50)
            ->get()
            ->map(fn (stdClass $row) => $this->present($row))
            ->all();
    }

    public function deliverDue(?string $onlySchedule = null): int
    {
        $now = now('UTC');
        $ids = DB::table('reminder_schedules')->where('status', 'active')
            ->whereNotNull('next_run_at')->where('next_run_at', '<=', $now)
            ->when($onlySchedule !== null, fn (Builder $query) => $query->where('schedule_key', $onlySchedule))
            ->orderBy('next_run_at')->limit(100)->pluck('schedule_key');
        $delivered = 0;

        foreach ($ids as $id) {
            $pushPayload = null;
            $delivered += DB::transaction(function () use ($id, $now, &$pushPayload): int {
                $schedule = DB::table('reminder_schedules')->where('schedule_key', $id)->lockForUpdate()->first();
                if (! $schedule || $schedule->status !== 'active' || ! $schedule->next_run_at
                    || Carbon::parse($schedule->next_run_at, 'UTC')->greaterThan($now)) {
                    return 0;
                }

                $recipient = DB::table('employees')->where('id', $schedule->recipient_employee_id)
                    ->where('organization_id', $schedule->organization_id)->where('active', true)->first();
                if (! $recipient || ($schedule->branch_id !== null && $recipient->branch_id !== $schedule->branch_id)) {
                    DB::table('reminder_schedules')->where('schedule_key', $id)
                        ->update(['status' => 'paused', 'updated_at' => $now]);

                    return 0;
                }

                $template = json_decode($schedule->notification_template ?? 'null', true);
                if (! is_array($template) || empty($template['title']) || empty($template['body'])) {
                    DB::table('reminder_schedules')->where('schedule_key', $id)
                        ->update(['status' => 'paused', 'updated_at' => $now]);

                    return 0;
                }

                $occurrence = Carbon::parse($schedule->next_run_at, 'UTC');
                $exists = DB::table('notifications')->where('related_type', 'schedule')
                    ->where('related_id', $id)->where('scheduled_for', $occurrence)
                    ->where('recipient_employee_id', $recipient->id)->exists();
                if (! $exists) {
                    $key = (string) Str::ulid();
                    DB::table('notifications')->insert([
                        'notification_key' => $key,
                        'organization_id' => $schedule->organization_id,
                        'branch_id' => $recipient->branch_id,
                        'recipient_employee_id' => $recipient->id,
                        'category' => $schedule->notification_category,
                        'title' => $template['title'],
                        'body' => $template['body'],
                        'status' => 'delivered',
                        'delivered_at' => $now,
                        'scheduled_for' => $occurrence,
                        'retry_attempts' => 0,
                        'max_retries' => (int) (json_decode($schedule->retry_policy ?? 'null', true)['max_attempts'] ?? 0),
                        'related_type' => 'schedule',
                        'related_id' => $id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    DB::table('delivery_logs')->insert([
                        'delivery_key' => (string) Str::ulid(),
                        'notification_id' => $key,
                        'organization_id' => $schedule->organization_id,
                        'channel' => 'inbox',
                        'status' => 'delivered',
                        'attempt_number' => 1,
                        'attempted_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $pushPayload = [
                        'key' => $key,
                        'organization_id' => $schedule->organization_id,
                        'recipient_id' => $recipient->id,
                        'title' => $template['title'],
                        'body' => $template['body'],
                        'category' => $schedule->notification_category,
                        'schedule_id' => $id,
                    ];
                }

                $next = $this->nextOccurrence($schedule, $occurrence);
                DB::table('reminder_schedules')->where('schedule_key', $id)->update([
                    'last_run_at' => $occurrence,
                    'next_run_at' => $next,
                    'status' => $next ? 'active' : 'completed',
                    'updated_at' => $now,
                ]);

                return $exists ? 0 : 1;
            }, 3);

            if ($pushPayload !== null) {
                app(FcmService::class)->dispatchNotification(
                    $pushPayload['key'],
                    $pushPayload['organization_id'],
                    $pushPayload['recipient_id'],
                    $pushPayload['title'],
                    $pushPayload['body'],
                    '/#communications/inbox',
                    ['category' => $pushPayload['category'], 'schedule_id' => $pushPayload['schedule_id']],
                );
            }
        }

        return $delivered;
    }

    private function nextOccurrence(stdClass $schedule, Carbon $occurrence): ?Carbon
    {
        if ($schedule->schedule_type === 'one_time') {
            return null;
        }

        $timezone = $schedule->timezone;
        if (! $timezone) {
            return null;
        }
        $anchor = CarbonImmutable::parse($schedule->starts_at, 'UTC')->setTimezone($timezone);
        $current = CarbonImmutable::instance($occurrence)->setTimezone($timezone);
        $days = (int) floor(max(0, $anchor->diffInDays($current)));
        $months = max(0, ($current->year - $anchor->year) * 12 + $current->month - $anchor->month);
        $next = match ($schedule->schedule_type) {
            'daily' => $anchor->addDays($days + 1),
            'weekly' => $anchor->addWeeks(intdiv($days, 7) + 1),
            'monthly' => $anchor->addMonthsNoOverflow($months + 1),
            default => null,
        };
        if (! $next) {
            return null;
        }
        $next = Carbon::instance($next)->setTimezone('UTC');

        return $schedule->ends_at && $next->greaterThan(Carbon::parse($schedule->ends_at, 'UTC')) ? null : $next;
    }

    private function scoped(stdClass $actor): Builder
    {
        $query = DB::table('reminder_schedules')->where('organization_id', $actor->organization_id);

        if ($actor->role !== 'super_admin') {
            $query->where('branch_id', $actor->branch_id);
        }

        return $query;
    }

    private function resolveBranch(stdClass $actor, ?string $requested): ?string
    {
        if ($actor->role === 'super_admin') {
            abort_unless(
                $requested === null || DB::table('branches')->where('id', $requested)->where('organization_id', $actor->organization_id)->exists(),
                422,
                'The selected branch is not in this organization.'
            );

            return $requested;
        }

        abort_unless(
            $requested === null || $requested === $actor->branch_id,
            422,
            'You can only create schedules for your own branch.'
        );

        return $actor->branch_id;
    }

    private function present(stdClass $row): array
    {
        $policy = $row->retry_policy ? json_decode($row->retry_policy, true) : null;

        return [
            'id' => $row->schedule_key,
            'organization_id' => $row->organization_id,
            'branch_id' => $row->branch_id,
            'recipient_employee_id' => $row->recipient_employee_id,
            'timezone' => $row->timezone,
            'title' => $row->title,
            'schedule_type' => $row->schedule_type,
            'cron_expression' => $row->cron_expression,
            'starts_at' => $row->starts_at,
            'next_run_at' => $row->next_run_at,
            'last_run_at' => $row->last_run_at,
            'ends_at' => $row->ends_at,
            'recurrence_rules' => $row->recurrence_rules ? json_decode($row->recurrence_rules, true) : null,
            'notification_category' => $row->notification_category,
            'notification_template' => $row->notification_template ? json_decode($row->notification_template, true) : null,
            'status' => $row->status,
            'retry_policy' => is_array($policy) ? $policy : [
                'max_attempts' => 3,
                'backoff_type' => 'exponential',
                'initial_delay_seconds' => 60,
                'max_delay_seconds' => null,
                'jitter_percent' => 0,
                'retry_on_statuses' => ['failed', 'bounced', 'timeout'],
            ],
            'escalation_rules' => $row->escalation_rules ? json_decode($row->escalation_rules, true) : null,
            'created_by_employee_id' => $row->created_by_employee_id,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }
}
