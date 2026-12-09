<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Staging readiness
    |--------------------------------------------------------------------------
    |
    | These values decide which live checks the readiness report can run. Leave
    | a value empty until the approved staging reference is available in the
    | secret store. An empty value makes its check report a missing reference
    | instead of passing on a guess.
    |
    */

    'gateway_url' => env('READINESS_GATEWAY_URL'),

    'expected_environment' => env('READINESS_EXPECTED_ENV', 'staging'),

    'queue_wait_seconds' => (int) env('READINESS_QUEUE_WAIT_SECONDS', 5),

    'telephony' => [
        'provider' => env('TELEPHONY_PROVIDER'),

        'exotel' => [
            'subdomain' => env('EXOTEL_SUBDOMAIN'),
            'account_sid' => env('EXOTEL_ACCOUNT_SID'),
            'api_key' => env('EXOTEL_API_KEY'),
            'api_token' => env('EXOTEL_API_TOKEN'),
            'numbers' => array_values(array_filter(array_map('trim', explode(',', (string) env('EXOTEL_TEST_NUMBERS', ''))))),
        ],
    ],

];
