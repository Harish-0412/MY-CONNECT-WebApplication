<?php

use App\Http\Controllers\DemoSessionController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/capabilities', [DemoSessionController::class, 'capabilities']);

    if (DemoSessionController::enabled()) {
        Route::post('/demo/session', [DemoSessionController::class, 'store'])->middleware('throttle:30,1');
    }

    Route::middleware(['auth:sanctum', 'cache.headers:no_store'])->group(function (): void {
        Route::get('/me', [WorkspaceController::class, 'me']);
        Route::get('/workspace', [WorkspaceController::class, 'index']);
        Route::delete('/session', [DemoSessionController::class, 'destroy']);
    });
});
