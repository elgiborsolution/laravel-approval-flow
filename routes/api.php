<?php

use ElgiborSolution\Support\Http\PackageRoutes;
use ESolution\ApprovalFlow\Http\Controllers\ApprovalAdminController;
use ESolution\ApprovalFlow\Http\Controllers\ApprovalController;
use ESolution\ApprovalFlow\Http\Middleware\EnsureAuthenticated;
use ESolution\ApprovalFlow\Http\Middleware\RequireTenant;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Approval Flow routes: two sibling PackageRoutes::api() groups
|--------------------------------------------------------------------------
|
| config('approval-flow.routes'): prefix + middleware (approval API),
| admin_prefix + admin_middleware (admin API). The package guards are
| appended in code: EnsureAuthenticated (require_identity), RequireTenant
| (api_require_tenant / admin_require_tenant) and a per-route `can:`
| permission (approval-flow.permissions).
|
*/
$guards = function (array $stack, string $requireTenantKey): array {
    if (config('approval-flow.routes.require_identity', true)) {
        $stack[] = EnsureAuthenticated::class;
    }
    if (config("approval-flow.routes.{$requireTenantKey}", true)) {
        $stack[] = RequireTenant::class;
    }

    return $stack;
};

$can = fn (string $key) => array_filter(['can:'.config("approval-flow.permissions.{$key}")], fn ($m) => $m !== 'can:');

PackageRoutes::api('approval-flow', function () use ($can) {
    Route::post('/check', [ApprovalController::class, 'check']);
    Route::post('/submit', [ApprovalController::class, 'submit'])->middleware($can('requests_create'));
    Route::get('/pending', [ApprovalController::class, 'pending']);
    Route::get('/subjects/{type}/{id}', [ApprovalController::class, 'timeline']);

    Route::prefix('/{instanceId}')->group(function () {
        Route::post('/approve', [ApprovalController::class, 'approve']);
        Route::post('/reject', [ApprovalController::class, 'reject']);
        Route::post('/return', [ApprovalController::class, 'returnForRevision']);
        Route::post('/resubmit', [ApprovalController::class, 'resubmit']);
        Route::get('/status', [ApprovalController::class, 'status']);
        Route::get('/history', [ApprovalController::class, 'history']);
        Route::post('/cancel', [ApprovalController::class, 'cancel']);
        Route::post('/delegate', [ApprovalController::class, 'delegate']);

        // Instant approval
        Route::post('/instant/challenge', [ApprovalController::class, 'instantChallenge']);
        Route::post('/instant/verify', [ApprovalController::class, 'instantVerify']);
    });
}, ['middleware' => $guards(config('approval-flow.routes.middleware', ['api', 'auth:api']), 'api_require_tenant')]);

PackageRoutes::api('approval-flow', function () use ($can) {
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
}, [
    'prefix' => trim((string) config('approval-flow.routes.admin_prefix', 'api/approval-admin'), '/'),
    'middleware' => $guards(config('approval-flow.routes.admin_middleware', ['api', 'auth:api']), 'admin_require_tenant'),
]);
