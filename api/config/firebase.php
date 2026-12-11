<?php

return [
    'project_id' => env('FIREBASE_PROJECT_ID') ?: 'my-connect-63690',
    'web_api_key' => env('FIREBASE_WEB_API_KEY') ?: 'AIzaSyA5jU8eVbzF-Oz-7s0TSSLRI4V8jl69l4g',
    'messaging_sender_id' => env('FIREBASE_MESSAGING_SENDER_ID') ?: '190329077421',
    'app_id' => env('FIREBASE_APP_ID') ?: '1:190329077421:web:a640986bdd349e801dd024',
    'fcm' => [
        'enabled' => filter_var(env('FCM_ENABLED', true), FILTER_VALIDATE_BOOL),
        'vapid_key' => env('FIREBASE_VAPID_KEY'),
        'service_account_json' => env('FIREBASE_SERVICE_ACCOUNT_JSON'),
        'credentials_path' => env('FIREBASE_CREDENTIALS_PATH'),
        'timeout_seconds' => (int) env('FCM_TIMEOUT_SECONDS', 8),
    ],
];
