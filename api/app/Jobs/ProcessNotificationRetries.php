<?php

namespace App\Jobs;

use App\Workflow\FcmService;
use App\Workflow\RetryPolicy;
use App\Workflow\WorkerStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ProcessNotificationRetries implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        WorkerStatus::started('notifications-retry');
        $now = now('UTC');

        $pending = DB::table('notifications')
            ->where('status', 'failed')
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', $now)
            ->whereColumn('retry_attempts', '<', 'max_retries')
            ->limit(100)
            ->get();

        foreach ($pending as $notification) {
            $this->attemptRetry($notification);
        }
        WorkerStatus::completed('notifications-retry');
    }

    public function failed(Throwable $error): void
    {
        WorkerStatus::failed('notifications-retry', $error);
    }

    private function attemptRetry(object $notification): void
    {
        DB::transaction(function () use ($notification): void {
            $notification = DB::table('notifications')->where('notification_key', $notification->notification_key)
                ->lockForUpdate()->first();
            $now = now('UTC');
            if (! $notification || $notification->status !== 'failed' || ! $notification->next_retry_at
                || Carbon::parse($notification->next_retry_at, 'UTC')->greaterThan($now)
                || $notification->retry_attempts >= $notification->max_retries) {
                return;
            }
            $attempt = (int) $notification->retry_attempts + 1;
            $deliveryKey = (string) Str::ulid();
            $logAttempt = DB::table('delivery_logs')->where('notification_id', $notification->notification_key)->count() + 1;

            DB::table('delivery_logs')->insert([
                'delivery_key' => $deliveryKey,
                'notification_id' => $notification->notification_key,
                'organization_id' => $notification->organization_id,
                'channel' => 'inbox',
                'status' => 'pending',
                'attempt_number' => $logAttempt,
                'attempted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $policy = $this->policyFor($notification);
            if (! RetryPolicy::shouldRetry($policy, 'failed', (int) $notification->retry_attempts)) {
                DB::table('notifications')
                    ->where('notification_key', $notification->notification_key)
                    ->update(['next_retry_at' => null, 'updated_at' => $now]);
                $this->markLog($deliveryKey, 'failed', 'Retry limit reached.');

                return;
            }

            // Inbox rows are stored directly; re-delivery means the item is visible again.
            DB::table('notifications')
                ->where('notification_key', $notification->notification_key)
                ->update([
                    'status' => 'delivered',
                    'delivered_at' => $now,
                    'retry_attempts' => $attempt,
                    'next_retry_at' => null,
                    'updated_at' => $now,
                ]);

            $this->markLog($deliveryKey, 'delivered', null);

            DB::afterCommit(function () use ($notification): void {
                app(FcmService::class)->dispatchNotification(
                    $notification->notification_key,
                    $notification->organization_id,
                    $notification->recipient_employee_id,
                    $notification->title,
                    $notification->body,
                    $notification->action_url ?? '/#communications/inbox',
                    ['category' => $notification->category, 'retry' => '1'],
                );
            });
        }, 3);
    }

    private function markLog(string $deliveryKey, string $status, ?string $error): void
    {
        DB::table('delivery_logs')
            ->where('delivery_key', $deliveryKey)
            ->update([
                'status' => $status,
                'error_message' => $error,
                'updated_at' => now('UTC'),
            ]);
    }

    private function policyFor(object $notification): array
    {
        $default = [
            'max_attempts' => (int) $notification->max_retries,
            'backoff_type' => 'exponential',
            'initial_delay_seconds' => 60,
            'max_delay_seconds' => null,
            'jitter_percent' => 0,
            'retry_on_statuses' => ['failed', 'bounced', 'timeout'],
        ];

        if (($notification->related_type ?? null) !== 'schedule' || empty($notification->related_id)) {
            return $default;
        }

        $schedule = DB::table('reminder_schedules')
            ->where('schedule_key', $notification->related_id)
            ->where('organization_id', $notification->organization_id)
            ->first(['retry_policy']);

        if (! $schedule || ! $schedule->retry_policy) {
            return $default;
        }

        $policy = json_decode($schedule->retry_policy, true);
        if (! is_array($policy)) {
            return $default;
        }

        return array_merge($default, $policy, ['max_attempts' => (int) $notification->max_retries]);
    }
}
