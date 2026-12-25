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
| Default: ['api', 'auth:api'].
|
*/
$apiMiddleware = config('approval-flow.routes.api_middleware', ['api', 'auth:api']);

// Append EnsureAuthenticated unless explicitly disabled
if (config('approval-flow.routes.require_identity', true)) {
    $apiMiddleware[] = EnsureAuthenticated::class;
}

// Append RequireTenant for SaaS multi-tenant deployments
if (config('approval-flow.routes.api_require_tenant', true)) {
    $apiMiddleware[] = RequireTenant::class;
}

$can = fn (string $key) => array_filter(['can:'.config("approval-flow.permissions.{$key}")], fn ($m) => $m !== 'can:');

Route::prefix('api/approval')->middleware($apiMiddleware)->group(function () use ($can) {
    Route::post('/check', [ApprovalController::class, 'check']);
    Route::post('/submit', [ApprovalController::class, 'submit'])->middleware($can('requests_create'));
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
| Protected by auth (admin_middleware), EnsureAuthenticated, RequireTenant
| and a per-route permission (approval-flow.permissions, via `can:`).
|
*/
$adminMiddleware = config('approval-flow.routes.admin_middleware', ['api', 'auth:api']);

// Append package-level guards unless explicitly disabled
if (config('approval-flow.routes.require_identity', true)) {
    $adminMiddleware[] = EnsureAuthenticated::class;
}
if (config('approval-flow.routes.admin_require_tenant', true)) {
    $adminMiddleware[] = RequireTenant::class;
}

Route::prefix('api/approval-admin')->middleware($adminMiddleware)->group(function () use ($can) {
    // Settings
    Route::get('/settings', [ApprovalAdminController::class, 'listSettings'])->middleware($can('settings_view'));
    Route::put('/settings', [ApprovalAdminController::class, 'updateSettings'])->middleware($can('settings_edit'));

    // Workflows
    Route::get('/workflows', [ApprovalAdminController::class, 'listWorkflows'])->middleware($can('workflows_view'));
    Route::post('/workflows', [ApprovalAdminController::class, 'createWorkflow'])->middleware($can('workflows_create'));
    Route::get('/workflows/{id}', [ApprovalAdminController::class, 'showWorkflow'])->middleware($can('workflows_view'));
    Route::post('/workflows/{id}/publish', [ApprovalAdminController::class, 'publishWorkflow'])->middleware($can('workflows_publish'));

    // Rules
    Route::get('/rules', [ApprovalAdminController::class, 'listRules'])->middleware($can('rules_view'));
    Route::post('/rules', [ApprovalAdminController::class, 'createRule'])->middleware($can('rules_create'));
    Route::post('/rules/{id}/activate', [ApprovalAdminController::class, 'activateRule'])->middleware($can('rules_activate'));

    // Metrics & Audit
    Route::get('/metrics', [ApprovalAdminController::class, 'metrics'])->middleware($can('metrics_view'));
    Route::get('/audit/verify', [ApprovalAdminController::class, 'verifyAudit'])->middleware($can('audit_view'));
    Route::get('/audit/checkpoints', [ApprovalAdminController::class, 'listCheckpoints'])->middleware($can('audit_view'));
});
