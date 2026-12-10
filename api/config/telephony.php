<?php

return [
    'provider' => env('TELEPHONY_PROVIDER', 'fake'),

    'webhook_secret' => env('TELEPHONY_WEBHOOK_SECRET'),

    'webhook_base_url' => env('TELEPHONY_WEBHOOK_BASE_URL'),

    'stale_minutes' => (int) env('TELEPHONY_STALE_MINUTES', 3),

    'max_reconcile_attempts' => (int) env('TELEPHONY_MAX_RECONCILE_ATTEMPTS', 5),

    'inbox_retention_days' => (int) env('TELEPHONY_INBOX_RETENTION_DAYS', 30),

    'default_country' => env('TELEPHONY_DEFAULT_COUNTRY', 'IN'),

    'allow_manual_dial' => filter_var(env('TELEPHONY_ALLOW_MANUAL_DIAL', true), FILTER_VALIDATE_BOOL),

    'allowed_dial_patterns' => [
        '/^\+91[6-9]\d{9}$/',
        '/^\+1[2-9]\d{9}$/',
    ],

    'blocked_dial_prefixes' => [
        '+911800',
        '+911860',
        '+91900',
        '+91140',
        '+1900',
    ],

    'contact_windows' => [
        'enforce' => filter_var(env('TELEPHONY_ENFORCE_CONTACT_WINDOWS', false), FILTER_VALIDATE_BOOL),
        'start_hour' => (int) env('TELEPHONY_CONTACT_WINDOW_START', 9),
        'end_hour' => (int) env('TELEPHONY_CONTACT_WINDOW_END', 21),
    ],

    'dnd' => [
        'require_fresh_scrub' => filter_var(env('TELEPHONY_REQUIRE_FRESH_DND', false), FILTER_VALIDATE_BOOL),
        'freshness_days' => (int) env('TELEPHONY_DND_FRESHNESS_DAYS', 7),
    ],

    'limits' => [
        'employee_per_minute' => (int) env('TELEPHONY_EMPLOYEE_PER_MINUTE', 5),
        'employee_daily_calls' => (int) env('TELEPHONY_EMPLOYEE_DAILY_CALLS', 150),
        'customer_daily_calls' => (int) env('TELEPHONY_CUSTOMER_DAILY_CALLS', 3),
        'organization_daily_calls' => (int) env('TELEPHONY_ORG_DAILY_CALLS', 5000),
        'account_max_concurrency' => (int) env('TELEPHONY_ACCOUNT_MAX_CONCURRENCY', 10),
        'reserved_inbound_headroom' => (int) env('TELEPHONY_RESERVED_INBOUND_HEADROOM', 2),
        'branch_max_concurrency' => (int) env('TELEPHONY_BRANCH_MAX_CONCURRENCY', 5),
    ],

    'exotel' => [
        'ca_bundle' => env('TELEPHONY_CA_BUNDLE'),
        'subdomain' => env('EXOTEL_SUBDOMAIN'),
        'account_sid' => env('EXOTEL_ACCOUNT_SID'),
        'api_key' => env('EXOTEL_API_KEY'),
        'api_token' => env('EXOTEL_API_TOKEN'),
        'numbers' => array_values(array_filter(array_map('trim', explode(',', (string) env('EXOTEL_TEST_NUMBERS', ''))))),
        'timeout_seconds' => (int) env('EXOTEL_TIMEOUT_SECONDS', 10),
        'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('EXOTEL_WEBHOOK_IPS', ''))))),
    ],
];
