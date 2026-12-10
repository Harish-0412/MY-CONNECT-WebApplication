<?php

namespace App\Workflow;

use Illuminate\Support\Carbon;

class RetryPolicy
{
    /**
     * Calculate the next retry time based on a detailed policy.
     *
     * Policy structure:
     * - max_attempts: int (0-10)
     * - backoff_type: 'linear' | 'exponential' | 'fixed'
     * - initial_delay_seconds: int
     * - max_delay_seconds: int|null
     * - jitter_percent: int (0-50) - randomization percentage
     * - retry_on_statuses: array of statuses that trigger retry
     */
    public static function nextRetryTime(array $policy, int $attemptNumber): ?Carbon
    {
        $maxAttempts = $policy['max_attempts'] ?? 3;
        if ($attemptNumber >= $maxAttempts) {
            return null;
        }

        $initialDelay = $policy['initial_delay_seconds'] ?? 60;
        $backoffType = $policy['backoff_type'] ?? 'exponential';
        $maxDelay = $policy['max_delay_seconds'] ?? null;
        $jitterPercent = $policy['jitter_percent'] ?? 0;

        $delay = match ($backoffType) {
            'linear' => $initialDelay * ($attemptNumber + 1),
            'exponential' => $initialDelay * (2 ** $attemptNumber),
            'fixed' => $initialDelay,
            default => $initialDelay,
        };

        if ($maxDelay !== null && $delay > $maxDelay) {
            $delay = $maxDelay;
        }

        if ($jitterPercent > 0) {
            $jitterAmount = $delay * ($jitterPercent / 100);
            $jitter = random_int((int) (-$jitterAmount), (int) $jitterAmount);
            $delay = max(1, $delay + $jitter);
        }

        return now('UTC')->addSeconds($delay);
    }

    public static function shouldRetry(array $policy, string $status, int $attemptNumber): bool
    {
        $maxAttempts = $policy['max_attempts'] ?? 3;
        if ($attemptNumber >= $maxAttempts) {
            return false;
        }

        $retryOn = $policy['retry_on_statuses'] ?? ['failed', 'bounced', 'timeout'];

        return in_array($status, $retryOn, true);
    }

    public static function describePolicy(array $policy): array
    {
        $delays = [];
        $maxAttempts = $policy['max_attempts'] ?? 3;
        $initialDelay = $policy['initial_delay_seconds'] ?? 60;
        $backoffType = $policy['backoff_type'] ?? 'exponential';
        $maxDelay = $policy['max_delay_seconds'] ?? null;

        for ($i = 0; $i < $maxAttempts; $i++) {
            $delay = match ($backoffType) {
                'linear' => $initialDelay * ($i + 1),
                'exponential' => $initialDelay * (2 ** $i),
                'fixed' => $initialDelay,
                default => $initialDelay,
            };

            if ($maxDelay !== null && $delay > $maxDelay) {
                $delay = $maxDelay;
            }

            $delays[] = $delay;
        }

        return [
            'max_attempts' => $maxAttempts,
            'backoff_type' => $backoffType,
            'initial_delay_seconds' => $initialDelay,
            'delays_sequence_seconds' => $delays,
            'total_max_wait_seconds' => array_sum($delays),
            'jitter_percent' => $policy['jitter_percent'] ?? 0,
            'retry_on_statuses' => $policy['retry_on_statuses'] ?? ['failed', 'bounced', 'timeout'],
        ];
    }
}
