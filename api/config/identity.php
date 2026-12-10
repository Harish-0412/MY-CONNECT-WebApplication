<?php

return [
    'frontend_url' => env('FRONTEND_URL'),
    'invitation_minutes' => (int) env('IDENTITY_INVITATION_MINUTES', 1440),
    'challenge_minutes' => (int) env('IDENTITY_CHALLENGE_MINUTES', 5),
    'attempts_per_minute' => (int) env('IDENTITY_ATTEMPTS_PER_MINUTE', 8),
    'minimum_password_length' => (int) env('IDENTITY_MIN_PASSWORD_LENGTH', 12),
    'require_mfa' => (bool) env('IDENTITY_REQUIRE_MFA', true),
    'allow_legacy_activation' => (bool) env('IDENTITY_ALLOW_LEGACY_ACTIVATION', false),
    'expose_invitation_links' => (bool) env('IDENTITY_EXPOSE_INVITATION_LINKS', false),
    'extension_start' => (int) env('WORKFORCE_EXTENSION_START', 1000),
    'extension_end' => (int) env('WORKFORCE_EXTENSION_END', 999999),
    'stream_seconds' => (int) env('WORKFORCE_STREAM_SECONDS', 25),
    'stream_poll_ms' => (int) env('WORKFORCE_STREAM_POLL_MS', 400),
];
