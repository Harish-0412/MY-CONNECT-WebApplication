<?php

use App\Http\Controllers\AvailabilityController;
use App\Http\Controllers\CrmAssignmentController;
use App\Http\Controllers\CrmCatalogController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\CrmImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemoSessionController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\GovernanceController;
use App\Http\Controllers\IdentityController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationBulkSetupController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\TelephonyController;
use App\Http\Controllers\TelephonySettingsController;
use App\Http\Controllers\TelephonyWebhookController;
use App\Http\Controllers\WorkflowController;
use App\Http\Controllers\WorkforceStreamController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\RequireIdentitySession;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/capabilities', [DemoSessionController::class, 'capabilities']);

    if (DemoSessionController::enabled()) {
        Route::post('/demo/session', [DemoSessionController::class, 'store'])->middleware('throttle:30,1');
    }

    Route::match(['get', 'post'], '/telephony/webhooks/{provider}', TelephonyWebhookController::class)
        ->middleware('throttle:120,1');

    Route::delete('/session', [IdentityController::class, 'logout']);
    Route::prefix('identity')->middleware('throttle:identity')->group(function (): void {
        Route::post('/login', [IdentityController::class, 'login']);
        Route::post('/register', [RegistrationController::class, 'store']);
        Route::post('/firebase/session', [RegistrationController::class, 'session']);
        Route::post('/firebase/accept-invitation', [RegistrationController::class, 'accept']);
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
        Route::get('/dashboard', DashboardController::class)->middleware(RequireIdentitySession::class.':workforce');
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
        Route::prefix('crm')->middleware(RequireIdentitySession::class.':workforce')->controller(CrmImportController::class)->group(function (): void {
            Route::get('/imports', 'index');
            Route::post('/imports', 'store')->middleware('throttle:30,1');
            Route::get('/imports/{id}', 'show');
            Route::get('/imports/{id}/rows', 'rows');
            Route::get('/imports/{id}/errors', 'errors');
            Route::post('/imports/{id}/commit', 'commit');
        });
        Route::prefix('crm')->middleware(RequireIdentitySession::class.':workforce')->controller(CrmAssignmentController::class)->group(function (): void {
            Route::get('/queues', 'queue');
            Route::get('/assignment-owners', 'owners');
            Route::post('/assignments', 'assign');
            Route::post('/assignments/round-robin', 'roundRobin');
            Route::get('/leads/{id}/assignments', 'history');
        });
        Route::prefix('privacy')->middleware(RequireIdentitySession::class.':workforce')->controller(PrivacyController::class)->group(function (): void {
            Route::get('/requests', 'index');
            Route::post('/requests', 'store');
            Route::get('/requests/{id}', 'show');
            Route::patch('/requests/{id}', 'transition');
            Route::post('/requests/{id}/fulfil', 'fulfil');
            Route::get('/contacts/{contact}/preferences', 'preferences');
            Route::put('/contacts/{contact}/preferences', 'savePreference');
        });
        Route::prefix('organization')->middleware(RequireIdentitySession::class.':workforce')->group(function (): void {
            Route::get('/', [OrganizationController::class, 'index']);
            Route::patch('/', [OrganizationController::class, 'settings']);
            Route::prefix('bulk-setup')->controller(OrganizationBulkSetupController::class)->group(function (): void {
                Route::get('/template', 'template');
                Route::get('/', 'index');
                Route::post('/', 'store')->middleware('throttle:30,1');
                Route::get('/{id}', 'show');
                Route::get('/{id}/rows', 'rows');
                Route::post('/{id}/commit', 'commit');
            });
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
        Route::prefix('readiness')->middleware(RequireIdentitySession::class.':workforce')->controller(ReadinessController::class)->group(function (): void {
            Route::get('/', 'index');
            Route::post('/runs', 'run')->middleware('throttle:10,1');
            Route::post('/approvals', 'approve');
        });
        Route::prefix('telephony')->middleware(RequireIdentitySession::class.':workforce')->controller(TelephonyController::class)->group(function (): void {
            Route::get('/settings', [TelephonySettingsController::class, 'show']);
            Route::put('/settings', [TelephonySettingsController::class, 'update'])->middleware('throttle:15,1,telephony-settings');
            Route::get('/availability', [AvailabilityController::class, 'index']);
            Route::put('/availability', [AvailabilityController::class, 'update'])->middleware('throttle:120,1,telephony-availability');
            Route::get('/admission-context', 'admissionContext');
            Route::put('/endpoint', 'updateEndpoint')->middleware('throttle:15,1');
            Route::get('/calls', 'index');
            Route::post('/calls', 'store')->middleware('throttle:30,1');
            Route::get('/calls/{id}', 'show');
            Route::post('/calls/{id}/abort', 'abort');
            Route::delete('/calls/{id}', 'destroy');
            Route::post('/calls/{id}/events', 'simulate')->middleware('throttle:60,1');
            Route::post('/calls/{id}/disposition', 'disposition');
            Route::get('/dispositions/pending', 'pendingDispositions');
            Route::post('/dispositions/{id}/correct', 'correctDisposition');
            Route::get('/tasks', 'tasks');
            Route::patch('/tasks/{id}', 'updateTask');
            Route::post('/tasks/{id}/call', 'callTask')->middleware('throttle:30,1');
            Route::get('/inbox', 'inbox');
            Route::post('/reconcile', 'reconcile')->middleware('throttle:10,1');
        });
        Route::prefix('governance')->middleware(RequireIdentitySession::class.':workforce')->group(function (): void {
            Route::get('/administrators', [GovernanceController::class, 'administrators']);
            Route::post('/administrators', [GovernanceController::class, 'invite'])->middleware('throttle:identity');
            Route::post('/administrators/{employee}/resend', [GovernanceController::class, 'resend'])->middleware('throttle:identity');
            Route::post('/administrators/{employee}/deactivate', [GovernanceController::class, 'deactivate']);
            Route::get('/audit', [GovernanceController::class, 'audit']);
        });
        Route::prefix('notifications')->middleware(RequireIdentitySession::class.':workforce')->group(function (): void {
            Route::get('/', [NotificationController::class, 'index']);
            Route::get('/sent', [NotificationController::class, 'sent']);
            Route::get('/recipients', [NotificationController::class, 'recipients']);
            Route::post('/messages', [NotificationController::class, 'sendMessage'])->middleware('throttle:60,1');
            Route::get('/threads/{threadKey}', [NotificationController::class, 'thread']);
            Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
            Route::get('/fcm/config', [NotificationController::class, 'fcmConfig']);
            Route::post('/fcm/tokens', [NotificationController::class, 'registerFcmToken'])->middleware('throttle:30,1');
            Route::delete('/fcm/tokens', [NotificationController::class, 'unregisterFcmToken']);
            Route::get('/{id}', [NotificationController::class, 'show']);
            Route::patch('/{id}/read', [NotificationController::class, 'markRead']);
            Route::patch('/{id}/acknowledge', [NotificationController::class, 'acknowledge']);
            Route::post('/{id}/cancel', [NotificationController::class, 'cancel']);
            Route::get('/{id}/delivery-status', [NotificationController::class, 'deliveryStatus']);
        });
        Route::prefix('schedules')->middleware(RequireIdentitySession::class.':workforce')->group(function (): void {
            Route::get('/', [ScheduleController::class, 'index']);
            Route::post('/', [ScheduleController::class, 'store']);
            Route::get('/recipients', [ScheduleController::class, 'recipients']);
            Route::get('/context', [ScheduleController::class, 'context']);
            Route::get('/calendar', [ScheduleController::class, 'calendar']);
            Route::get('/upcoming', [ScheduleController::class, 'upcoming']);
            Route::get('/{id}', [ScheduleController::class, 'show']);
            Route::patch('/{id}', [ScheduleController::class, 'update']);
        });
        Route::prefix('workflow')->middleware(RequireIdentitySession::class.':workforce')->group(function (): void {
            Route::get('/release-proof', [WorkflowController::class, 'proofStatus']);
            Route::post('/release-proof', [WorkflowController::class, 'runProof']);
            Route::get('/delivery-status', [WorkflowController::class, 'deliveryStatus']);
            Route::post('/delivery-recovery', [WorkflowController::class, 'recoverDelivery']);
            Route::get('/policies', [WorkflowController::class, 'policies']);
            Route::put('/policies', [WorkflowController::class, 'savePolicy']);
            Route::get('/tasks', [WorkflowController::class, 'tasks']);
        });
    });
});
