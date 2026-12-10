<?php

namespace App\Telephony;

use Carbon\CarbonImmutable;

final readonly class NormalizedProviderEvent
{
    /**
     * @param  list<array<string, mixed>>  $legs
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public string $provider,
        public string $accountKey,
        public string $eventKey,
        public ?string $providerCallId,
        public ?string $requestId,
        public string $eventType,
        public string $normalizedState,
        public ?string $terminalOutcome,
        public ?string $providerStatus,
        public CarbonImmutable $occurredAt,
        public ?int $durationSeconds = null,
        public ?int $customerDurationSeconds = null,
        public ?string $recordingRef = null,
        public array $legs = [],
        public array $rawPayload = [],
    ) {}
}
