<?php

namespace App\Jobs;

use App\Workflow\RetryPolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessNotificationRetries implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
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
    }

    private function attemptRetry(object $notification): void
    {
        $attempt = (int) $notification->retry_attempts + 1;
        $now = now('UTC');

        DB::table('delivery_logs')->insert([
            'delivery_key' => (string) Str::ulid(),
            'notification_id' => $notification->notification_key,
            'organization_id' => $notification->organization_id,
            'channel' => 'inbox',
            'status' => 'pending',
            'attempt_number' => $attempt,
            'attempted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $policy = $this->policyFor($notification);
        if (! RetryPolicy::shouldRetry($policy, 'failed', (int) $notification->retry_attempts)) {
            DB::table('notifications')
                ->where('notification_key', $notification->notification_key)
                ->update(['next_retry_at' => null, 'updated_at' => $now]);
            $this->markLog($notification->notification_key, $attempt, 'failed', 'Retry limit reached.');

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

        $this->markLog($notification->notification_key, $attempt, 'delivered', null);
    }

    private function markLog(string $notificationKey, int $attempt, string $status, ?string $error): void
    {
        DB::table('delivery_logs')
            ->where('notification_id', $notificationKey)
            ->where('attempt_number', $attempt)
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
