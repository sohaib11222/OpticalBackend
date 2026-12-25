<?php

use App\Http\Controllers\Api\V1\AdminController;
use App\Http\Controllers\Api\V1\AdminOperationsController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\OperatorController;
use App\Http\Controllers\Api\V1\VistaAuthController;
use App\Http\Middleware\AdminShopContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// These are first-party session APIs: every request receives Laravel web/CSRF middleware.
// Sanctum resolves the authenticated session; no browser bearer tokens are issued.
Route::middleware('web')->prefix('v1')->group(function () {
    Route::get('auth/vista/config', [VistaAuthController::class, 'config']);
    Route::post('auth/vista/start', [VistaAuthController::class, 'start'])->middleware('throttle:login');
    Route::post('auth/vista/finish', [VistaAuthController::class, 'finish'])->middleware('throttle:login');
    Route::get('health', fn () => response()->json(['status' => 'ok']));
    Route::get('auth/verify-email/{id}/{hash}', [AuthController::class, 'verify'])->middleware(['signed:relative', 'throttle:verification'])->name('verification.verify');
    Route::post('auth/accept-invitation', [\App\Http\Controllers\Api\V1\EmployeeController::class, 'accept'])->middleware('throttle:recovery');
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:recovery');
    foreach (['auth' => 'shop', 'admin/auth' => 'admin'] as $prefix => $actor) {
        Route::prefix($prefix)->group(function () use ($actor) {
            // Return the token for this audience's session; a shared XSRF cookie
            // can be overwritten by another tab on the same hostname.
            Route::get('csrf', fn (Request $r) => response()->json(['token' => $r->session()->token()])->header('Cache-Control', 'no-store'));
            Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
            Route::post('forgot-password', [AuthController::class, 'forgot'])->middleware('throttle:recovery');
            Route::post('reset-password', [AuthController::class, 'reset'])->middleware('throttle:recovery');
            Route::middleware(['auth:sanctum', 'session.valid', 'actor:'.$actor])->group(function () {
                Route::get('me', [AuthController::class, 'me']);
                Route::post('logout', [AuthController::class, 'logout']);
                Route::post('verification-notification', [AuthController::class, 'resend'])->middleware('throttle:verification');
                Route::post('password/change-code', [AuthController::class, 'sendPasswordChangeCode'])->middleware('throttle:recovery');
                Route::post('password/verify-code', [AuthController::class, 'verifyPasswordChangeCode'])->middleware('throttle:recovery');
                Route::post('password', [AuthController::class, 'changePassword'])->middleware('throttle:recovery');
            });
        });
    }
    Route::prefix('auth/operators')->middleware(['auth:sanctum', 'session.valid', 'actor:shop', 'account.verified', 'tenant', \App\Http\Middleware\Vista360SubscriptionAccess::class])->group(function () {
        Route::get('/', [OperatorController::class, 'index']);
        Route::post('trust', [OperatorController::class, 'trust'])->middleware('throttle:operator-credentials')->block(10, 5);
        Route::delete('trust', [OperatorController::class, 'endTrust'])->block(10, 5);
        Route::post('switch', [OperatorController::class, 'switch'])->middleware('throttle:operator-credentials')->block(10, 5);
        Route::put('pin', [OperatorController::class, 'pin'])->middleware('throttle:operator-credentials')->block(10, 5);
    });
    Route::middleware(['auth:sanctum', 'session.valid', 'actor:shop', 'account.verified', 'tenant', \App\Http\Middleware\Vista360SubscriptionAccess::class, 'throttle:operator-credentials'])->group(function () {
        Route::post('employees/{id}/reset-pin', [\App\Http\Controllers\Api\V1\EmployeeController::class, 'resetPin'])->whereNumber('id');
        Route::post('employees/{id}/reset-password', [\App\Http\Controllers\Api\V1\EmployeeController::class, 'resetPassword'])->whereNumber('id');
    });
    Route::middleware(['auth:sanctum', 'session.valid', 'actor:shop', 'account.verified', 'tenant', \App\Http\Middleware\Vista360SubscriptionAccess::class, \App\Http\Middleware\WorkspaceAccess::class])->group(base_path('routes/workspace.php'));

    // Seller warehouse has a fresh provider-side access check on every operation.
    // Deliberately not mirrored into the platform administrator workspace.
    Route::middleware(['auth:sanctum', 'session.valid', 'actor:shop', 'account.verified', 'tenant', \App\Http\Middleware\InternalWarehouseErrors::class])->group(base_path('routes/internal_warehouse.php'));
    Route::prefix('admin')->middleware(['auth:sanctum', 'session.valid', 'actor:admin', 'account.verified'])->group(function () {
        Route::prefix('shops/{managedShop}/workspace')->whereNumber('managedShop')->middleware([AdminShopContext::class, \App\Http\Middleware\WorkspaceAccess::class])->group(base_path('routes/workspace.php'));
        Route::get('audit', [AdminOperationsController::class, 'audit']);
        Route::get('operations', [AdminOperationsController::class, 'health']);
        Route::get('vista360/plans', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'plans']);
        Route::post('vista360/plans', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'store']);
        Route::put('vista360/plans/{id}', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'update'])->whereNumber('id');
        Route::post('vista360/plans/{id}/availability', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'availability'])->whereNumber('id');
        Route::get('vista360/subscriptions', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'subscriptions']);
        Route::get('vista360/subscriptions/{uuid}', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'subscription'])->whereUuid('uuid');
        Route::post('vista360/subscriptions/manual-grant', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'manualGrant']);
        Route::post('vista360/subscriptions/{uuid}/action', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'action'])->whereUuid('uuid');
        Route::get('vista360/payments', [\App\Http\Controllers\Api\V1\AdminVista360Controller::class, 'payments']);
        Route::get('overview', [AdminController::class, 'overview']);
        Route::get('shops', [AdminController::class, 'shops']);
        Route::patch('shops/{shop}/status', [AdminController::class, 'status']);
        Route::get('support/tickets', [\App\Http\Controllers\Api\V1\AdminSupportTicketController::class, 'index']);
        Route::get('support/tickets/{id}', [\App\Http\Controllers\Api\V1\AdminSupportTicketController::class, 'show'])->whereNumber('id');
        Route::patch('support/tickets/{id}', [\App\Http\Controllers\Api\V1\AdminSupportTicketController::class, 'update'])->whereNumber('id');
        Route::post('support/tickets/{id}/messages', [\App\Http\Controllers\Api\V1\AdminSupportTicketController::class, 'reply'])->whereNumber('id');
        Route::get('support/tickets/{id}/attachments/{attachment}', [\App\Http\Controllers\Api\V1\AdminSupportTicketController::class, 'download'])->whereNumber(['id', 'attachment']);
        Route::get('support/administrators', [\App\Http\Controllers\Api\V1\AdminSupportTicketController::class, 'administrators']);
    });
});

Route::post('v1/integrations/vista/subscription-webhook', \App\Http\Controllers\Api\V1\VistaSubscriptionWebhookController::class)->middleware('throttle:120,1');
Route::match(['get', 'post'], 'v1/communications/preferences/{uuid}/{hash}', [\App\Http\Controllers\Api\V1\CommunicationWebhookController::class, 'preferences'])->whereUuid('uuid')->middleware('throttle:30,1');
