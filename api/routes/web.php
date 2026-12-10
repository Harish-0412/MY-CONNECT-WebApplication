<?php

use Illuminate\Support\Facades\Route;

// This app is an API server. The user interface runs in the web app.
// This page tells a visitor where to go instead of showing a 404 error.
Route::get('/', function () {
    return response()->json([
        'message' => 'MY CONNECT API is running.',
        'frontend' => 'http://127.0.0.1:3000',
        'health' => '/up',
        'api' => '/api/v1',
    ]);
});
