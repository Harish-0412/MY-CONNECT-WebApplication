<?php

return [
    'demo_sessions' => env('PHASE0_DEMO_SESSIONS', false),
    // Turn off only when the web server cannot serve a long-lived stream beside normal requests.
    'workforce_stream' => env('WORKFORCE_STREAM_ENABLED', true),
];
