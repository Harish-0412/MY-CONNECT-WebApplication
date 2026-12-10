<?php

namespace App\Telephony;

final readonly class ProviderDispatchResult
{
    public function __construct(
        public string $status,
        public ?string $providerCallId = null,
        public ?string $providerStatus = null,
        public ?string $publicIdentity = null,
        public ?string $errorMessage = null,
    ) {}
}
