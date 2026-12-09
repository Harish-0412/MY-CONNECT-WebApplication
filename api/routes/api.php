<?php

use App\Http\Controllers\CrmCatalogController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\CrmImportController;
use App\Http\Controllers\DemoSessionController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\GovernanceController;
use App\Http\Controllers\IdentityController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\WorkforceStreamController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\RequireIdentitySession;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/capabilities', [DemoSessionController::class, 'capabilities']);

    if (DemoSessionController::enabled()) {
        Route::post('/demo/session', [DemoSessionController::class, 'store'])->middleware('throttle:30,1');
    }

    Route::delete('/session', [IdentityController::class, 'logout']);
    Route::prefix('identity')->middleware('throttle:identity')->group(function (): void {
        Route::post('/login', [IdentityController::class, 'login']);
        Route::post('/mfa/challenge', [IdentityController::class, 'challenge']);
        Route::post('/accept-invitation', [IdentityController::class, 'activate']);
        Route::post('/forgot-password', [IdentityController::class, 'requestReset']);
        Route::post('/reset-password', [IdentityController::class, 'reset']);
        Route::middleware(['auth:sanctum', RequireIdentitySession::class.':enrollment'])->group(function (): void {
            Route::post('/mfa/enrollment', [IdentityController::class, 'beginEnrollment']);
            Route::post('/mfa/confirmation', [IdentityController::class, 'confirmEnrollment']);
        });
    });
    Route::get('/workforce/events', WorkforceStreamController::class)
        ->middleware(['auth:sanctum', RequireIdentitySession::class.':workforce', 'throttle:30,1']);
    Route::middleware(['auth:sanctum', 'cache.headers:no_store'])->group(function (): void {
        Route::get('/me', [WorkspaceController::class, 'me'])->middleware(RequireIdentitySession::class.':enrollment');
        Route::get('/workspace', [WorkspaceController::class, 'index'])->middleware(RequireIdentitySession::class);
        Route::get('/workspace/{employee}', [WorkspaceController::class, 'show'])->middleware(RequireIdentitySession::class);
        Route::prefix('crm')->middleware(RequireIdentitySession::class.':workforce')->controller(CrmController::class)->group(function (): void {
            Route::get('/contacts', 'contacts');
            Route::get('/contacts/{id}', 'contact');
            Route::get('/owners', 'owners');
            Route::post('/leads', 'intake');
            Route::get('/leads/{id}', 'lead');
            Route::patch('/leads/{id}/attribution', 'changeAttribution');
            Route::post('/leads/{id}/notes', 'note');
        });
        Route::prefix('crm')->middleware(RequireIdentitySession::class.':workforce')->controller(CrmCatalogController::class)->group(function (): void {
            Route::get('/catalog', 'effective');
            Route::get('/catalog-settings', 'settings');
            Route::post('/catalog-settings', 'create');
            Route::patch('/catalog-settings/{id}', 'update');
        });
        Route::prefix('crm/imports')->middleware(RequireIdentitySession::class.':workforce')->controller(CrmImportController::class)->group(function (): void {
            Route::post('/', 'upload');
            Route::get('/{id}', 'show');
            Route::post('/{id}/preview', 'refresh');
            Route::post('/{id}/commit', 'commit');
        });
        Route::prefix('organization')->middleware(RequireIdentitySession::class.':workforce')->group(function (): void {
            Route::get('/', [OrganizationController::class, 'index']);
            Route::patch('/', [OrganizationController::class, 'settings']);
            Route::controller(OrganizationController::class)->where(['kind' => 'branches|departments|teams'])->group(function (): void {
                Route::post('/{kind}', 'create');
                Route::get('/{kind}/{id}', 'show');
                Route::patch('/{kind}/{id}', 'update');
                Route::delete('/{kind}/{id}', 'remove');
            });
        });
        Route::prefix('workforce')->middleware(RequireIdentitySession::class.':workforce')->group(function (): void {
            Route::get('/options', [EmployeeController::class, 'options']);
            Route::get('/employees', [EmployeeController::class, 'index']);
            Route::post('/employees', [EmployeeController::class, 'invite']);
            Route::get('/employees/{employee}', [EmployeeController::class, 'show']);
            Route::patch('/employees/{employee}', [EmployeeController::class, 'update']);
            Route::post('/employees/{employee}/deactivate', [EmployeeController::class, 'deactivate']);
            Route::post('/employees/{employee}/resend', [EmployeeController::class, 'resend'])->middleware('throttle:identity');
        });
        Route::prefix('governance')->middleware(RequireIdentitySession::class.':workforce')->group(function (): void {
            Route::get('/administrators', [GovernanceController::class, 'administrators']);
            Route::post('/administrators', [GovernanceController::class, 'invite'])->middleware('throttle:identity');
            Route::post('/administrators/{employee}/resend', [GovernanceController::class, 'resend'])->middleware('throttle:identity');
            Route::post('/administrators/{employee}/deactivate', [GovernanceController::class, 'deactivate']);
            Route::get('/audit', [GovernanceController::class, 'audit']);
        });
    });
});
