# Laravel Approval Flow

[![PHP](https://img.shields.io/badge/PHP-8.3%2B-blue)](https://php.net)
[![Laravel](https://img.shields.io/badge/Laravel-11%20%7C%2012-red)](https://laravel.com)
[![License](https://img.shields.io/badge/License-Apache--2.0-blue)](LICENSE)

**Enterprise-grade, database-driven approval workflow engine for Laravel.**

Build multi-step, multi-tenant approval processes with conditional routing, SLA enforcement, instant approvals, tamper-proof audit trails, and full API support — right out of the box.

---

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
  - [Approval Modes](#approval-modes)
  - [Multi-Tenancy](#multi-tenancy)
  - [Security & Authorization](#security--authorization)
  - [Adapter Drivers](#adapter-drivers)
- [Quick Start](#quick-start)
  - [1. Add the Trait to Your Model](#1-add-the-trait-to-your-model)
  - [2. Implement the IdentityResolver](#2-implement-the-identityresolver)
  - [3. Create a Workflow via Admin API](#3-create-a-workflow-via-admin-api)
  - [4. Create a Rule](#4-create-a-rule)
  - [5. Check & Submit Approvals](#5-check--submit-approvals)
  - [6. Approve or Reject](#6-approve-or-reject)
- [Architecture Overview](#architecture-overview)
  - [Core Concepts](#core-concepts)
  - [Lifecycle Diagram](#lifecycle-diagram)
  - [Database Tables](#database-tables)
- [API Reference](#api-reference)
  - [Public API Routes](#public-api-routes)
  - [Admin API Routes](#admin-api-routes)
  - [Permissions](#permissions)
- [Using the WorkflowEngine Programmatically](#using-the-workflowengine-programmatically)
- [Rule Engine](#rule-engine)
  - [Condition Types](#condition-types)
  - [Available Operators](#available-operators)
- [Approver Resolvers](#approver-resolvers)
  - [Built-in: RoleBasedApproverResolver](#built-in-rolebasedapproverresolver)
  - [Custom Approver Resolver](#custom-approver-resolver)
- [Delegation](#delegation)
- [Instant Approval](#instant-approval)
- [SLA Enforcement](#sla-enforcement)
- [Outbox Pattern (Notifications)](#outbox-pattern-notifications)
- [Audit Trail & Hash Chain](#audit-trail--hash-chain)
- [Data Retention](#data-retention)
- [Metrics & Reporting](#metrics--reporting)
- [Artisan Commands](#artisan-commands)
- [Scheduler Setup](#scheduler-setup)
- [Extending the Package](#extending-the-package)
  - [Custom State Driver](#custom-state-driver)
  - [Custom Identity Resolver](#custom-identity-resolver)
  - [Custom Tenant Resolver](#custom-tenant-resolver)
  - [Custom Audit Anchor](#custom-audit-anchor)
  - [Custom SLA Actions](#custom-sla-actions)
- [Upgrading](#upgrading)
- [Testing](#testing)
- [License](#license)

---

## Features

| Category | Capability |
|---|---|
| **Workflow Engine** | Multi-step sequential approvals with configurable `any` or `all` approval types |
| **Rule Engine** | Conditional triggers based on action, field value, or detail-level data |
| **Multi-Tenant** | Shared-database tenancy via `X-Tenant` header with anti-spoofing protection |
| **Instant Approval** | Challenge-response authentication for real-time approvals (password re-auth) |
| **Delegation** | Per-task ad-hoc delegation + standing absence-based delegation records |
| **SLA Enforcement** | Configurable SLA rules per step with pluggable escalation actions |
| **Audit Trail** | Tamper-proof hash-chain logs with external anchoring support |
| **Outbox** | Guaranteed at-least-once event delivery with `SKIP LOCKED` + lease-based claiming |
| **Metrics** | Periodic instrumentation (pending/approved/rejected counts, SLA breaches, latency) |
| **Data Retention** | Configurable purge policies for logs and instances |
| **Optimistic Locking** | Version-based concurrency control on instances preventing race conditions |
| **Idempotency** | `X-Idempotency-Key` header support for safe retries on approve/reject operations |
| **REST API** | Complete HTTP API for both public operations and admin management |

---

## Requirements

- **PHP** ≥ 8.3
- **Laravel** 12.x or 13.x
- **Database** MySQL 8+ (for generated columns) or PostgreSQL 14+

---

## Installation

### 1. Add the Package

If the package is in a local `packages/` directory (monorepo), add the repository to your app's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "packages/e-solution/laravel-approval-flow"
        }
    ]
}
```

Then require it:

```bash
composer require e-solution/laravel-approval-flow
```

### 2. Publish Configuration

```bash
php artisan vendor:publish --tag=approval-flow-config
```

This publishes `config/approval-flow.php` where you can customize all settings.

### 3. Publish & Run Migrations

```bash
php artisan vendor:publish --tag=approval-flow-migrations
php artisan migrate
```

> **Note:** Migrations are also auto-loaded by the service provider. Publishing is optional if you need to customize them.

### 4. Identity, tenant and auth

The default `identity_resolver` is `SharedDbTenantResolver`: the actor is `auth()->user()` (any guard, incl. laravel-auth / Passport) and the tenant is read from the user attribute named by `tenant_attribute` (default `tenant_id`; e.g. `organization_id`). Without an authenticated user every route returns 401 (fail closed); setting `identity_resolver` to `null` rejects every request. Replace it only if your actor/tenant comes from elsewhere ([custom resolver](#2-implement-the-identityresolver)).

```php
'identity_resolver' => \ESolution\ApprovalFlow\Drivers\SharedDbTenantResolver::class,
'tenant_attribute'  => 'tenant_id', // attribute on your User model
```

Users without a tenant value get 403 on tenant-required routes (`api_require_tenant` / `admin_require_tenant`, both on by default; turn them off for single-tenant apps). The `api` guard must exist (`auth:api` is in the default middleware); change the middleware if you use another guard.

### 5. Host model requirements

- **Status column:** `EloquentStateDriver` writes `pending_approval` / `approved` / `rejected` / `cancelled` to the column named by `default_status_field` (default `status_txt`) on the approvable model. Add that column, change the setting, or bind your own `state_driver`. `rejected` is written only when the workflow's `rejection_target` is `draft` (default) or `previous_step` / `specific_step` has no step to return to; otherwise a rejection sends the request back to that step and the column stays `pending_approval`.
- **Register approvables** in `approvable_types` with their tenant column (see [Check & Submit](#5-check--submit-approvals)).
- **Approvers:** the built-in `role` resolver reads `auth.providers.users.model` with either a `roles()` (many-to-many) or `role()` (laravel-auth, `users.roles_id`) relation, limited to the tenant when the users table has the `tenant_attribute` column.
- **Rules** created via the admin API start as `draft`; activate them with `POST /api/approval-admin/rules/{id}/activate`.

---

## Configuration

The full configuration lives in `config/approval-flow.php`. Below are the most important sections.

### Approval Modes

```php
// config/approval-flow.php
'default_mode' => 'none', // Options: 'none', 'regular', 'instant'
```

| Mode | Behavior |
|---|---|
| `none` | No approval required — all actions pass through |
| `regular` | Multi-step workflow with assigned approvers |
| `instant` | Single-step with challenge-response re-authentication |

Modes are resolved with **5-level precedence** (most specific wins):

1. **Tenant + Module** — per-tenant, per-module override
2. **Tenant Global** — per-tenant default
3. **System + Module** — system-wide, per-module
4. **System Global** — system-wide default
5. **Config File** — package default (`default_mode`)

DB levels are rows in `approval_settings` with key **`approval_flow`**. Set the caller's tenant mode via the admin API
(`Approval.Settings.Edit`); add `module` for a per-module override:

```bash
curl -X PUT http://your-app/api/approval-admin/settings \
  -H "Content-Type: application/json" -H "Authorization: Bearer <token>" \
  -d '{"key": "approval_flow", "value": "regular", "module": "purchasing"}'
```

`key` and `value` are only validated as strings: another key is stored but never read as the mode, and a value
other than `none` / `regular` / `instant` resolves to `none`. `GET /api/approval-admin/settings` returns
`{"data": {"mode": "regular"}}` for the caller's tenant (tenant-global, no module). From PHP:
`app(ESolution\ApprovalFlow\Services\ConfigResolver::class)->set('approval_flow', 'regular', $tenantId, $module)`.

### Multi-Tenancy

```php
'tenant_resolver' => SharedDbTenantResolver::class,

'routes' => [
    // Require a tenant (resolved from the authenticated user) on admin routes
    'admin_require_tenant' => true,

    // Require a resolved tenant on public API routes
    'api_require_tenant' => true,
],
```

The `SharedDbTenantResolver` resolves tenant context in this priority:

1. **Authenticated user's `tenant_id`** — primary source of truth
2. **stancl/tenancy** active tenant — if the framework is used
3. **`X-Tenant` header** — ONLY when no user is authenticated (service-to-service)
4. `null` — system-level context

> **Security:** The `X-Tenant` header is **never blindly trusted**. If a user is authenticated, their `tenant_id` takes precedence. Mismatched headers are logged and ignored. The admin controller and `RequireTenant` middleware read the tenant only from the `IdentityResolver`, never from the raw header.

### Security & Authorization

```php
// Enforce authorization at service layer (not just HTTP)
'enforce_service_auth' => true,

// Who can read approval instance data
'read_access_level' => 'actor', // 'tenant' or 'actor'

// Actor types that bypass read access checks
'read_access_admin_types' => [], // e.g. ['admin', 'superadmin']

// Requester may never approve/reject/instant-approve their own request,
// gets no task on it, and cannot be delegated to
'allow_self_approval' => false,

// Authentication & identity enforcement
'routes' => [
    'require_identity' => true, // Block anonymous requests
],
```

| Setting | Description |
|---|---|
| `enforce_service_auth` | When `true`, all service methods (approve, reject, cancel, delegate) enforce authorization even when called from code, not just HTTP |
| `read_access_level` | `'tenant'` = any user in the same tenant can read; `'actor'` = only submitter, approvers, or admin types |
| `allow_self_approval` | `false` (default) blocks self-approval; applied while `enforce_service_auth` is on |
| `fallback_approver` | Assigned when the requester is a step's only approver. If null, the request stays pending without tasks (cancellable) and an `approval.needs_attention` outbox event is queued |
| `require_identity` | Appends `EnsureAuthenticated` middleware that rejects requests without a resolved identity |

### Adapter Drivers

```php
'state_driver'      => EloquentStateDriver::class,      // Updates approvable model status
'identity_resolver' => null,                              // Set your custom resolver!
'tenant_resolver'   => SharedDbTenantResolver::class,    // Multi-tenant resolver
'audit_anchor'      => NullAuditAnchor::class,           // External tamper-proof store
'auth_verifier'     => PasswordReauthVerifier::class,    // Instant approval challenge
```

---

## Quick Start

### 1. Add the Trait to Your Model

```php
use ESolution\ApprovalFlow\Traits\HasApprovalFlow;

class PurchaseOrder extends Model
{
    use HasApprovalFlow;

    // The trait provides:
    // - approvalInstances()   → MorphMany relationship
    // - pendingApproval()     → Current pending instance
    // - hasPendingApproval()  → Boolean check
    // - latestApproval()      → Latest instance
}
```

### 2. Implement the IdentityResolver

Create a resolver that bridges the package with your app's authentication:

```php
// app/Services/AppIdentityResolver.php
namespace App\Services;

use ESolution\ApprovalFlow\Contracts\IdentityResolver;
use Illuminate\Support\Facades\Auth;

class AppIdentityResolver implements IdentityResolver
{
    public function getActorType(): string
    {
        return 'user';
    }

    public function getActorId(): string
    {
        return (string) (Auth::id() ?? 'system');
    }

    public function getTenantId(): ?string
    {
        $user = Auth::user();
        return $user?->tenant_id ? (string) $user->tenant_id : null;
    }
}
```

Register it in your config:

```php
// config/approval-flow.php
'identity_resolver' => \App\Services\AppIdentityResolver::class,
```

Or use the built-in `SharedDbTenantResolver` which works out of the box if your `User` model has a `tenant_id` attribute:

```php
'identity_resolver' => \ESolution\ApprovalFlow\Drivers\SharedDbTenantResolver::class,
```

### 3. Create a Workflow via Admin API

```bash
curl -X POST http://your-app/api/approval-admin/workflows \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <token>" \
  -d '{
    "slug": "purchase-order",
    "name": "Purchase Order Approval",
    "description": "Two-step approval for purchase orders",
    "rejection_target": "draft",
    "steps": [
      {
        "name": "Manager Review",
        "resolver_key": "role",
        "resolver_params": { "role_ids": ["manager-role-uuid"] },
        "approval_type": "any",
        "can_delegate": true
      },
      {
        "name": "Director Approval",
        "resolver_key": "role",
        "resolver_params": { "role_ids": ["director-role-uuid"] },
        "approval_type": "all",
        "can_delegate": false
      }
    ]
  }'
```

Then **publish** the workflow to make it active:

```bash
curl -X POST http://your-app/api/approval-admin/workflows/{workflow-id}/publish \
  -H "Authorization: Bearer <token>"
```

### 4. Create a Rule

Rules determine **when** an approval is triggered:

```bash
curl -X POST http://your-app/api/approval-admin/rules \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <token>" \
  -d '{
    "module": "purchase-order",
    "slug": "high-value-po",
    "name": "High Value Purchase Orders",
    "condition_type": "field",
    "conditions": {
      "field": "amount",
      "operator": ">",
      "value": 10000000
    },
    "workflow_id": "<workflow-uuid>",
    "priority": 1
  }'
```

### 5. Check & Submit Approvals

**Check** if an action needs approval:

```bash
curl -X POST http://your-app/api/approval/check \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <token>" \
  -d '{
    "module": "purchase-order",
    "action": "create",
    "data": { "amount": 50000000 }
  }'
```

Response:

```json
{
  "data": {
    "required": true,
    "mode": "regular",
    "rule_id": "rule-uuid",
    "workflow_id": "workflow-uuid"
  }
}
```

**Submit** for approval:

```bash
curl -X POST http://your-app/api/approval/submit \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <token>" \
  -d '{
    "module": "purchase-order",
    "approvable_type": "App\\Models\\PurchaseOrder",
    "approvable_id": "po-uuid-here",
    "action": "create",
    "metadata": { "requested_by": "John Doe" }
  }'
```

The workflow is resolved server-side: with `action`, the rules are evaluated against data loaded from the approvable model itself (client `data` is ignored for routing; put notes in `metadata`), otherwise the module's default workflow is used. `workflow_id` / `rule_id` in the request body are ignored.

The approvable must be registered in `approvable_types` (alias => class; morph-map aliases also work), for every submit. The model is loaded by id and its tenant column must equal the caller's tenant (else 404). A tenant-scoped type whose model lacks the column is rejected (422, fail closed).

```php
'approvable_types' => [
    'purchase-order' => App\Models\PurchaseOrder::class,          // tenant column: tenant_id
    'inventory.document' => [                                     // key = morph class / alias
        'model' => ESolution\Inventory\Models\Document::class,
        'tenant_column' => 'organization_id',
    ],
    'global-thing' => ['model' => App\Models\Thing::class, 'tenant_scoped' => false], // explicit opt-out
],
```
 When the module has active rules, `action` is required (422 without it). The default `EloquentStateDriver` also only writes status to registered models. Implement `ESolution\ApprovalFlow\Contracts\ProvidesApprovalData` (`approvalData()`, `approvalDetailData()`) to choose the routing fields; otherwise the model's attributes are used. Code calling `WorkflowEngine::submit()` directly may still pass a `workflowId` / `ruleId`; they must be active, belong to the caller's tenant (or be system-level), and a rule must match the module and point at that workflow.

### 6. Approve or Reject

**Get pending tasks** for the current user:

```bash
curl http://your-app/api/approval/pending \
  -H "Authorization: Bearer <token>"
```

**Approve** a task:

```bash
curl -X POST http://your-app/api/approval/{instance-id}/approve \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <token>" \
  -H "X-Idempotency-Key: unique-key-for-retry-safety" \
  -d '{
    "task_id": "task-uuid",
    "comment": "Approved. Looks good."
  }'
```

**Reject** a task:

```bash
curl -X POST http://your-app/api/approval/{instance-id}/reject \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <token>" \
  -d '{
    "task_id": "task-uuid",
    "comment": "Budget exceeded. Please revise."
  }'
```

---

## Architecture Overview

### Core Concepts

| Concept | Description |
|---|---|
| **Workflow** | A named, versioned sequence of approval steps. Can be `draft`, `active`, or `retired`. |
| **Workflow Step** | A single stage in a workflow with an approver resolver, approval type (`any` / `all`), and delegation permissions. |
| **Rule** | Condition that determines when a workflow should be triggered. Matches on `action`, `field`, or `field_detail`. |
| **Instance** | A single run of a workflow for a specific approvable model. States: `pending`, `approved`, `rejected`, `cancelled`. |
| **Task** | An assignment for one approver at a specific step. States: `pending`, `approved`, `rejected`, `delegated`, `expired`, `auto_approved`. |
| **Log** | Hash-chained audit record of every action taken on an instance. |

### Lifecycle Diagram

```
┌──────────┐     ┌────────────┐     ┌──────────────┐
│  Check   │────▶│   Submit   │────▶│  Step 1 Tasks │
│ Required │     │  Instance  │     │   Created     │
└──────────┘     └────────────┘     └──────┬───────┘
                                           │
                                    ┌──────▼───────┐
                                    │  Approve /   │
                                    │  Reject Task │
                                    └──────┬───────┘
                                           │
                              ┌────────────┼────────────┐
                              │            │            │
                     ┌────────▼──┐  ┌──────▼─────┐  ┌──▼──────────┐
                     │ All tasks │  │  Rejected  │  │  More steps  │
                     │ approved  │  │  → Draft   │  │  → Advance   │
                     │ → Done ✓  │  │  or Route  │  │  to next     │
                     └───────────┘  └────────────┘  └─────────────┘
```

### Database Tables

All tables use the configurable prefix (default: `approval_`):

| Table | Purpose |
|---|---|
| `approval_settings` | Key-value config at tenant/module granularity |
| `approval_rules` | Conditional triggers linking modules to workflows |
| `approval_workflows` | Workflow definitions with versioning |
| `approval_workflow_steps` | Ordered steps within a workflow |
| `approval_instances` | Active workflow runs for approvable models |
| `approval_tasks` | Individual approver assignments per step |
| `approval_logs` | Hash-chained audit trail |
| `approval_audit_checkpoints` | Batch-level audit anchoring |
| `approval_delegations` | Standing delegation records (absence/leave) |
| `approval_sla_rules` | SLA time limits per step |
| `approval_outbox` | Event queue for guaranteed delivery |
| `approval_metrics` | Time-series performance metrics |
| `approval_retention_policies` | Data retention configuration |
| `approval_challenges` | Instant approval challenge tokens |

---

## API Reference

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`).

### Public API Routes

All routes are prefixed with `/api/approval` and use configured middleware.

| Method | Endpoint | Description | Request Body |
|---|---|---|---|
| `POST` | `/check` | Check if action needs approval | `module`, `action`, `data?`, `detail_data?` |
| `POST` | `/submit` | Submit new approval request (workflow resolved server-side; needs `Approval.Requests.Create`) | `module`, `approvable_type`, `approvable_id`, `action?`, `metadata?` |
| `GET` | `/pending` | List pending tasks for current user | — |
| `POST` | `/{instanceId}/approve` | Approve a task | `task_id`, `comment?` |
| `POST` | `/{instanceId}/reject` | Reject a task | `task_id`, `comment?` |
| `GET` | `/{instanceId}/status` | Get instance status with tasks | — |
| `GET` | `/{instanceId}/history` | Get audit trail with hash verification | — |
| `POST` | `/{instanceId}/cancel` | Cancel a pending instance | `comment?` |
| `POST` | `/{instanceId}/delegate` | Delegate a task | `task_id`, `delegate_type`, `delegate_id`, `comment?` |
| `POST` | `/{instanceId}/instant/challenge` | Request instant approval challenge | — |
| `POST` | `/{instanceId}/instant/verify` | Verify challenge & approve | `challenge_id`, `response`, `comment?` |

**Headers:**

| Header | Required | Description |
|---|---|---|
| `X-Tenant` | No | Ignored for authenticated users with a `tenant_id` (tenant comes from the user) |
| `X-Idempotency-Key` | No | Prevents duplicate approve/reject operations |
| `Authorization` | Yes | Token for the `api` guard (default middleware `['api', 'auth:api']`) |

### Admin API Routes

All routes are prefixed with `/api/approval-admin`, require an authenticated user, a tenant resolved from that user, and the listed permission.

| Method | Endpoint | Description | Permission |
|---|---|---|---|
| `GET` | `/settings` | Get current approval mode | `Approval.Settings.View` |
| `PUT` | `/settings` | Update a setting for the caller's tenant (`key`, `value`, `module?`); mode key is `approval_flow` (see [Approval Modes](#approval-modes)) | `Approval.Settings.Edit` |
| `GET` | `/workflows` | List workflows (paginated) | `Approval.Workflows.View` |
| `POST` | `/workflows` | Create a new workflow with steps | `Approval.Workflows.Create` |
| `GET` | `/workflows/{id}` | Show workflow details with steps & SLA rules | `Approval.Workflows.View` |
| `POST` | `/workflows/{id}/publish` | Publish draft → active (retires previous) | `Approval.Workflows.Publish` |
| `GET` | `/rules` | List approval rules (paginated) | `Approval.Rules.View` |
| `POST` | `/rules` | Create a new rule (status `draft`) | `Approval.Rules.Create` |
| `POST` | `/rules/{id}/activate` | Draft → active (retires the previous active version of the slug; workflow must be active) | `Approval.Rules.Activate` |
| `GET` | `/metrics` | Get metrics history (`module?`, `limit?`) | `Approval.Metrics.View` |
| `GET` | `/audit/verify` | Verify hash chain for an instance (`instance_id`) | `Approval.AuditLogs.View` |
| `GET` | `/audit/checkpoints` | List audit checkpoints (paginated) | `Approval.AuditLogs.View` |

### Permissions

Names follow `Module.Resource.Action` and live in `config('approval-flow.permissions')`, so you can rename them. They are checked with Laravel's Gate (`can:` route middleware). With `elgibor-solution/laravel-authentication` v2 they resolve through role permissions automatically; otherwise define Gates for them.

| Permission | Allows |
|---|---|
| `Approval.Requests.Create` | Submit a request (`POST /api/approval/submit`); set `permissions.requests_create` to null to allow any authenticated user |
| `Approval.Settings.View` | Read the approval mode |
| `Approval.Settings.Edit` | Change approval settings |
| `Approval.Workflows.View` | List / show workflows |
| `Approval.Workflows.Create` | Create draft workflows |
| `Approval.Workflows.Publish` | Activate a draft workflow |
| `Approval.Rules.View` | List rules |
| `Approval.Rules.Create` | Create rules |
| `Approval.Rules.Activate` | Activate a draft rule |
| `Approval.Metrics.View` | Read metrics |
| `Approval.AuditLogs.View` | Verify audit chains, list checkpoints |
| `Approval.Requests.InstantApprove` | Instant-approve every remaining step of a request without being an approver on each step |

```bash
php artisan authentication:sync-permissions Approval.Requests.Create Approval.Settings.View Approval.Settings.Edit \
  Approval.Workflows.View Approval.Workflows.Create Approval.Workflows.Publish \
  Approval.Rules.View Approval.Rules.Create Approval.Rules.Activate Approval.Metrics.View Approval.AuditLogs.View \
  Approval.Requests.InstantApprove
```

Other public `/api/approval/*` routes need authentication only; who may act is decided by task assignment. Delegation targets must be existing users (default guard's user provider) of the request's tenant who have no task in that step yet.

---

## Using the WorkflowEngine Programmatically

You can bypass the HTTP layer and use services directly:

```php
use ESolution\ApprovalFlow\Services\WorkflowEngine;

$engine = app(WorkflowEngine::class);

// Check if approval is required
$result = $engine->checkApprovalRequired(
    module: 'invoice',
    action: 'create',
    data: ['amount' => 50000000],
    tenantId: $tenantId,
);

if ($result['required']) {
    // Submit for approval
    $instance = $engine->submit(
        module: 'invoice',
        approvableType: Invoice::class,
        approvableId: $invoice->id,
        workflowId: $result['workflow_id'],
        ruleId: $result['rule_id'],
        tenantId: $tenantId,
    );
}

// Approve a task
$task = $engine->approve(
    taskId: $taskId,
    comment: 'Approved',
    tenantId: $tenantId,
);

// Reject a task
$task = $engine->reject(
    taskId: $taskId,
    comment: 'Please revise the amount',
    tenantId: $tenantId,
);

// Cancel an instance
$instance = $engine->cancel($instanceId, 'No longer needed');

// Get instance status
$status = $engine->getStatus($instanceId);

// Get pending tasks for an actor
$tasks = $engine->getPendingTasks('user', $userId, $tenantId);
```

---

## Rule Engine

The rule engine evaluates conditions from `approval_rules` to determine if an action should trigger a workflow.

### Condition Types

#### 1. Action Condition

Matches a specific action name:

```json
{
    "condition_type": "action",
    "conditions": {
        "action": "create"
    }
}
```

Or match multiple actions:

```json
{
    "condition_type": "action",
    "conditions": {
        "actions": ["create", "update"]
    }
}
```

#### 2. Field Condition

Matches when a field in the request data meets a comparison:

```json
{
    "condition_type": "field",
    "conditions": {
        "field": "amount",
        "operator": ">",
        "value": 10000000
    }
}
```

#### 3. Field Detail Condition

Matches when any row in the detail data meets a condition. Optionally includes a header check:

```json
{
    "condition_type": "field_detail",
    "conditions": {
        "header": {
            "field": "total",
            "operator": ">=",
            "value": 5000000
        },
        "field": "item_price",
        "operator": ">=",
        "value": 1000000
    }
}
```

### Available Operators

| Operator | Description |
|---|---|
| `=`, `==` | Loose equality |
| `===` | Strict equality |
| `!=` | Loose inequality |
| `!==` | Strict inequality |
| `>` | Greater than (numeric) |
| `>=` | Greater than or equal (numeric) |
| `<` | Less than (numeric) |
| `<=` | Less than or equal (numeric) |
| `in` | Value is in array |
| `not_in` | Value is not in array |
| `contains` | String contains substring |

---

## Approver Resolvers

Each workflow step references a `resolver_key` to determine which approvers are assigned.

### Built-in: RoleBasedApproverResolver

Resolves approvers by role IDs from your user model:

```json
{
    "resolver_key": "role",
    "resolver_params": {
        "role_ids": ["role-uuid-1", "role-uuid-2"]
    }
}
```

This queries `auth.providers.users.model` via `whereHas('roles', ...)` or, if there is no `roles()` relation, `whereHas('role', ...)` (laravel-auth's single role on `users.roles_id`). When the users table has the `tenant_attribute` column, only users of the request's tenant are returned.

### Custom Approver Resolver

1. Implement the `ApproverResolver` contract:

```php
use ESolution\ApprovalFlow\Contracts\ApproverResolver;

class DepartmentHeadResolver implements ApproverResolver
{
    public function resolve(array $params, ?string $tenantId = null): array
    {
        $departmentId = $params['department_id'];

        $head = User::where('department_id', $departmentId)
            ->where('is_department_head', true)
            ->first();

        return $head
            ? [['type' => 'user', 'id' => (string) $head->id]]
            : [];
    }
}
```

2. Register it in your config:

```php
// config/approval-flow.php
'approver_resolvers' => [
    'role'       => \ESolution\ApprovalFlow\Drivers\RoleBasedApproverResolver::class,
    'dept_head'  => \App\Resolvers\DepartmentHeadResolver::class,
],
```

3. Use it in your workflow step:

```json
{
    "resolver_key": "dept_head",
    "resolver_params": { "department_id": "dept-uuid" }
}
```

---

## Delegation

### Ad-hoc Task Delegation

Reassign a pending task to another user via API:

```bash
curl -X POST http://your-app/api/approval/{instance-id}/delegate \
  -H "Content-Type: application/json" \
  -d '{
    "task_id": "task-uuid",
    "delegate_type": "user",
    "delegate_id": "other-user-uuid",
    "comment": "On leave, delegating to deputy"
  }'
```

> **Note:** The workflow step must have `can_delegate: true` for delegation to work.

### Standing Delegation (Programmatic)

Create absence-based delegation via the `DelegationService`:

```php
use ESolution\ApprovalFlow\Services\DelegationService;

app(DelegationService::class)->createDelegation(
    delegatorType: 'user',
    delegatorId: $userId,
    delegateType: 'user',
    delegateId: $deputyId,
    validFrom: '2026-04-01',
    validUntil: '2026-04-15',
    module: 'purchase-order', // null for all modules
    reason: 'Annual leave',
    tenantId: $tenantId,
);
```

---

## Instant Approval

For scenarios where an approver can approve **immediately** with re-authentication (e.g., a supervisor is physically present):

**Step 1: Request a challenge**

```bash
POST /api/approval/{instance-id}/instant/challenge
```

**Step 2: Verify the challenge with credentials**

```bash
POST /api/approval/{instance-id}/instant/verify
{
    "challenge_id": "challenge-uuid",
    "response": "user-password",
    "comment": "Approved on-site"
}
```

Who may instant-approve: a user holding `Approval.Requests.InstantApprove`, or a user who is an approver on **every remaining step** (current step: a pending task; later steps: returned by the step's resolver; on `all` steps they must be the only approver). The requester never can (unless `allow_self_approval`). On success the host model status is set to `approved` and an `approval.completed` outbox event is queued.

Configuration:

```php
'auth_verifier'          => PasswordReauthVerifier::class,
'challenge_ttl_seconds'  => 300,     // Challenge expires in 5 minutes
'challenge_max_attempts' => 3,       // Max verification attempts
```

---

## SLA Enforcement

Define time limits and escalation actions per workflow step.

### Configuration

Register SLA action classes:

```php
// config/approval-flow.php
'sla_actions' => [
    'send_reminder' => \App\Approval\SendReminderAction::class,
    'auto_approve'  => \App\Approval\AutoApproveAction::class,
    'escalate'      => \App\Approval\EscalateAction::class,
],

'sla_action_schemas' => [
    'send_reminder' => ['max_count' => 'required|integer'],
    'escalate'      => [
        'escalate_to_resolver_key' => 'required|string',
        'escalate_to_params'       => 'required|json',
    ],
],
```

### Implementing an SLA Action

```php
use ESolution\ApprovalFlow\Contracts\SlaAction;

class SendReminderAction implements SlaAction
{
    public function execute(string $instanceId, string $taskId, array $params): void
    {
        $task = ApprovalTask::findOrFail($taskId);
        // Send notification to assignee...
        Notification::send($task->assignee, new ApprovalReminder($instanceId));
    }
}
```

### Running SLA Checks

```bash
php artisan approval:check-sla
```

---

## Outbox Pattern (Notifications)

The outbox guarantees at-least-once delivery of approval events. Events are written to the `approval_outbox` table during transactions and processed asynchronously.

### Event Types

| Event | Trigger |
|---|---|
| `approval.submitted` | New instance created |
| `approval.step_advanced` | Instance moved to next step |
| `approval.completed` | All steps approved |
| `approval.needs_attention` | A step has no eligible approver (the requester is its only approver and no `fallback_approver` is set) |

### Configuration

```php
'outbox' => [
    'enabled'              => true,
    'max_attempts'         => 3,
    'retry_delay_seconds'  => 60,
    'lease_seconds'        => 300,
],
```

### Processing

```bash
# Process pending outbox entries
php artisan approval:process-outbox --batch=50

# Also recover expired leases (stalled workers)
php artisan approval:process-outbox --recover
```

---

## Audit Trail & Hash Chain

Every action on an approval instance is logged with a **hash chain** for tamper detection. Each log entry's hash is computed from its payload plus the previous entry's hash.

### Verify Integrity

Via API:

```bash
GET /api/approval/{instance-id}/history
```

Via Admin API:

```bash
GET /api/approval-admin/audit/verify?instance_id={uuid}
```

### External Anchoring

For compliance requirements, implement the `AuditAnchor` contract to anchor checkpoint hashes to an external tamper-proof store (e.g., AWS KMS, Azure Immutable Blob, blockchain):

```php
use ESolution\ApprovalFlow\Contracts\AuditAnchor;

class KmsAuditAnchor implements AuditAnchor
{
    public function anchor(string $batchId, string $batchHash, Carbon $start, Carbon $end): string
    {
        // Write to KMS or WORM storage
        return $kmsKeyArn;
    }

    public function verify(string $anchorRef, string $batchHash): bool
    {
        // Verify against KMS
        return true;
    }
}
```

Register it:

```php
'audit_anchor' => \App\Audit\KmsAuditAnchor::class,
```

---

## Data Retention

Configure how long approval data is kept:

```php
'retention' => [
    'logs_days'      => 365,   // Purge log entries older than this
    'instances_days' => 365,   // Skeletonize instances older than this
],
```

> **Note:** `instances_days` must be ≥ `logs_days` for FK integrity. Instances are **skeletonized** (PII stripped) rather than deleted.

Run manually:

```bash
php artisan approval:purge-retained --tenant=optional-tenant-id
```

---

## Metrics & Reporting

Periodic snapshots capture approval pipeline health:

```php
'metrics' => [
    'enabled'           => true,
    'snapshot_interval'  => 'hourly', // 'hourly' or 'daily'
],
```

Each snapshot records:

- `pending_count` — currently pending instances
- `approved_count` — approved in the period
- `rejected_count` — rejected in the period
- `sla_breach_count` — overdue tasks
- `avg_approval_latency_hours` — average time to complete

### View Metrics via API

```bash
GET /api/approval-admin/metrics?module=purchase-order&limit=24
```

### Manual Snapshot

```bash
php artisan approval:metrics-snapshot --tenant=optional --module=optional
```

---

## Artisan Commands

| Command | Description |
|---|---|
| `approval:process-outbox` | Process pending outbox entries for notifications |
| `approval:check-sla` | Detect and enforce SLA breaches |
| `approval:purge-retained` | Purge data older than retention threshold |
| `approval:metrics-snapshot` | Take a metrics snapshot |
| `approval:anchor-audit` | Create and anchor audit checkpoints |

### Options

```bash
# Outbox
php artisan approval:process-outbox --batch=100 --recover

# Retention
php artisan approval:purge-retained --tenant=tenant-uuid

# Metrics
php artisan approval:metrics-snapshot --tenant=tenant-uuid --module=invoice

# Audit
php artisan approval:anchor-audit --tenant=tenant-uuid
```

---

## Scheduler Setup

Add these to your `routes/console.php` (or `app/Console/Kernel.php`):

```php
use Illuminate\Support\Facades\Schedule;

// Process outbox (event delivery)
Schedule::command('approval:process-outbox --batch=50 --recover')
    ->everyMinute();

// Check SLA compliance
Schedule::command('approval:check-sla')
    ->everyFiveMinutes();

// Metrics snapshots
Schedule::command('approval:metrics-snapshot')
    ->hourly();

// Audit anchoring
Schedule::command('approval:anchor-audit')
    ->daily();

// Data retention purge
Schedule::command('approval:purge-retained')
    ->daily();
```

---

## Extending the Package

### Custom State Driver

The state driver syncs approval status back to your approvable model:

```php
use ESolution\ApprovalFlow\Contracts\ApprovableStateDriver;

class CustomStateDriver implements ApprovableStateDriver
{
    public function getStatus(string $approvableType, string $approvableId): ?string
    {
        $model = $approvableType::find($approvableId);
        return $model?->approval_status;
    }

    public function setStatus(string $approvableType, string $approvableId, string $status): void
    {
        $approvableType::where('id', $approvableId)
            ->update(['approval_status' => $status]);
    }
}
```

### Custom Identity Resolver

See [Implement the IdentityResolver](#2-implement-the-identityresolver).

### Custom Tenant Resolver

For database-per-tenant architectures:

```php
use ESolution\ApprovalFlow\Contracts\TenantConnectionResolver;

class PerDbTenantResolver implements TenantConnectionResolver
{
    public function resolveConnection(?string $tenantId): string
    {
        return $tenantId ? "tenant_{$tenantId}" : 'mysql';
    }
}
```

### Custom Audit Anchor

See [Audit Trail & Hash Chain](#audit-trail--hash-chain).

### Custom SLA Actions

See [SLA Enforcement](#sla-enforcement).

---

## Route Middleware Configuration

For production, configure your middleware stacks:

```php
// config/approval-flow.php
'routes' => [
    'enabled' => true,

    // Defaults; swap the guard if needed, e.g. 'auth:sanctum'
    'api_middleware' => ['api', 'auth:api'],

    // Admin routes also get a per-route `can:` permission check
    'admin_middleware' => ['api', 'auth:api'],

    // Tenant enforcement
    'admin_require_tenant' => true,
    'api_require_tenant'   => true,

    // Identity enforcement (defense-in-depth)
    'require_identity' => true,
],
```

To **disable** the package's built-in routes entirely (e.g., to define your own):

```php
'routes' => [
    'enabled' => false,
],
```

---

## Upgrading

### To 1.0 (security hardening)

- **Laravel 12/13 only.** Laravel 11 is dropped (security advisories).
- **Identity resolver:** the default is now `SharedDbTenantResolver` (reads `auth()->user()` and the `tenant_attribute`, default `tenant_id`). If you published the old config with `'identity_resolver' => null`, set it, or every HTTP request is rejected with 401. `X-Tenant` without an authenticated user is ignored unless `trust_tenant_header_without_user` is true.
- **Role resolver** now limits approvers to the request's tenant when the users table has the `tenant_attribute` column.
- **Register approvables:** list every submittable model in `approvable_types` (or your morph map); set `tenant_column` when it is not `tenant_id`, or `'tenant_scoped' => false` to opt out. Submit rejects unregistered types (422) and other tenants' records (404), and `EloquentStateDriver` no longer writes status to unregistered models (programmatic callers such as laravel-inventory must register their morph class too). Grant `Approval.Requests.Create` to submitters.
- **`AuthVerifier::verify()` signature** is now `verify($challengeId, $response, $actorType, $actorId, $payloadHash)`; custom verifiers must check the challenge belongs to that actor and payload.
- **Delegation** only to existing users of the request's tenant who have no task in the step yet.
- **Routes require auth by default:** `api_middleware` and `admin_middleware` default to `['api', 'auth:api']`. Set your guard in the published config if you use another one.
- **Admin permissions:** every admin route now requires a permission (see [Permissions](#permissions)). Create them and grant them to admin roles before deploying.
- **Tenant from the user:** the admin API and `RequireTenant` no longer read `X-Tenant`; the tenant comes from your `IdentityResolver`. Users without a resolvable tenant get 403 on tenant-required routes.
- **`POST /api/approval/submit` ignores `workflow_id` / `rule_id`.** Send `action` to route by rules; routing data comes from the approvable model (register it in `approvable_types`, optionally implement `ProvidesApprovalData`). Client `data` is not used. `WorkflowEngine::submit()` still accepts them but rejects workflows/rules from another tenant, inactive workflows, and rule/workflow/module mismatches (HTTP 422).
- **No self-approval by default** (`allow_self_approval => false`): the requester gets no task, cannot act on or be delegated a task of their own request. If the requester is a step's only approver, `fallback_approver` gets the task, else the request waits (pending, no task) with an `approval.needs_attention` event.
- **Instant approval** is limited to `Approval.Requests.InstantApprove` holders or approvers of every remaining step, and now sets the host model status to `approved`.
- **State machine:** when an `any` step completes, or any task is rejected, the remaining pending tasks of the request are set to `expired`. Tasks of a step the request has left can no longer be approved/rejected.

---

## Testing

Run the package tests:

```bash
composer install
composer test
```

Format code:

```bash
./vendor/bin/pint
```

---

## License

This package is open-sourced software licensed under the [Apache License 2.0](LICENSE).
