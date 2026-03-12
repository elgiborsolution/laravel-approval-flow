<?php

use ESolution\ApprovalFlow\Http\Controllers\ApprovalAdminController;
use ESolution\ApprovalFlow\Http\Controllers\ApprovalController;
use ESolution\ApprovalFlow\Http\Middleware\EnsureAuthenticated;
use ESolution\ApprovalFlow\Http\Middleware\RequireTenant;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Approval Flow Public API Routes
|--------------------------------------------------------------------------
|
| All state-changing endpoints are protected by EnsureAuthenticated
| middleware by default, which rejects requests without a resolved identity.
|
| Middleware stack is configurable via approval-flow.routes.api_middleware.
| Host app should add auth middleware, e.g. ['api', 'auth:sanctum']
|
*/
$apiMiddleware = config('approval-flow.routes.api_middleware', ['api']);

// Append EnsureAuthenticated unless explicitly disabled
if (config('approval-flow.routes.require_identity', true)) {
    $apiMiddleware[] = EnsureAuthenticated::class;
}

// Append RequireTenant for SaaS multi-tenant deployments
if (config('approval-flow.routes.api_require_tenant', true)) {
    $apiMiddleware[] = RequireTenant::class;
}

Route::prefix('api/approval')->middleware($apiMiddleware)->group(function () {
    Route::post('/check', [ApprovalController::class, 'check']);
    Route::post('/submit', [ApprovalController::class, 'submit']);
    Route::get('/pending', [ApprovalController::class, 'pending']);

    Route::prefix('/{instanceId}')->group(function () {
        Route::post('/approve', [ApprovalController::class, 'approve']);
        Route::post('/reject', [ApprovalController::class, 'reject']);
        Route::get('/status', [ApprovalController::class, 'status']);
        Route::get('/history', [ApprovalController::class, 'history']);
        Route::post('/cancel', [ApprovalController::class, 'cancel']);
        Route::post('/delegate', [ApprovalController::class, 'delegate']);

        // Instant approval
        Route::post('/instant/challenge', [ApprovalController::class, 'instantChallenge']);
        Route::post('/instant/verify', [ApprovalController::class, 'instantVerify']);
    });
});

/*
|--------------------------------------------------------------------------
| Approval Flow Admin API Routes
|--------------------------------------------------------------------------
|
| Protected by:
| 1. EnsureAuthenticated — rejects unauthenticated requests
| 2. RequireTenant — rejects requests without X-Tenant header
|
| Host app SHOULD add auth + authorization middleware:
|   'admin_middleware' => ['api', 'auth:sanctum', 'role:admin']
|
*/
$adminMiddleware = config('approval-flow.routes.admin_middleware', ['api']);

// Append package-level guards unless explicitly disabled
if (config('approval-flow.routes.require_identity', true)) {
    $adminMiddleware[] = EnsureAuthenticated::class;
}
if (config('approval-flow.routes.admin_require_tenant', true)) {
    $adminMiddleware[] = RequireTenant::class;
}

Route::prefix('api/approval-admin')->middleware($adminMiddleware)->group(function () {
    // Settings
    Route::get('/settings', [ApprovalAdminController::class, 'listSettings']);
    Route::put('/settings', [ApprovalAdminController::class, 'updateSettings']);

    // Workflows
    Route::get('/workflows', [ApprovalAdminController::class, 'listWorkflows']);
    Route::post('/workflows', [ApprovalAdminController::class, 'createWorkflow']);
    Route::get('/workflows/{id}', [ApprovalAdminController::class, 'showWorkflow']);
    Route::post('/workflows/{id}/publish', [ApprovalAdminController::class, 'publishWorkflow']);

    // Rules
    Route::get('/rules', [ApprovalAdminController::class, 'listRules']);
    Route::post('/rules', [ApprovalAdminController::class, 'createRule']);

    // Metrics & Audit
    Route::get('/metrics', [ApprovalAdminController::class, 'metrics']);
    Route::get('/audit/verify', [ApprovalAdminController::class, 'verifyAudit']);
    Route::get('/audit/checkpoints', [ApprovalAdminController::class, 'listCheckpoints']);
});
