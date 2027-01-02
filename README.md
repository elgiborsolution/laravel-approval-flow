# Laravel Approval Flow

[![PHP](https://img.shields.io/badge/PHP-8.3%2B-blue)](https://php.net)
[![Laravel](https://img.shields.io/badge/Laravel-12%20%7C%2013-red)](https://laravel.com)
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
  - [Responses (`ELGIBOR_RESPONSE_ENVELOPE`)](#responses-elgibor_response_envelope)
- [Permissions](#permissions)
- [Using the WorkflowEngine Programmatically](#using-the-workflowengine-programmatically)
- [Rule Engine](#rule-engine)
  - [Condition Types](#condition-types)
  - [Available Operators](#available-operators)
- [Approver Resolvers](#approver-resolvers)
  - [Built-in: RoleBasedApproverResolver](#built-in-rolebasedapproverresolver)
  - [Built-in: permission and requester_superior (2.1)](#built-in-permission-and-requester_superior-21)
  - [Custom Approver Resolver](#custom-approver-resolver)
- [Registration Workflows (2.1)](#registration-workflows-21)
  - [Step and workflow options](#step-and-workflow-options)
  - [Return for revision and resubmit](#return-for-revision-and-resubmit)
  - [Timeline API](#timeline-api)
  - [Recipe: registration workflow](#recipe-registration-workflow)
- [Delegation](#delegation)
- [Instant Approval](#instant-approval)
- [SLA Enforcement](#sla-enforcement)
- [Events](#events)
- [Audit Trail & Hash Chain](#audit-trail--hash-chain)
- [Data Retention](#data-retention)
- [Metrics & Reporting](#metrics--reporting)
- [Artisan Commands](#artisan-commands)
- [Scheduler Setup](#scheduler-setup)
- [Extending the Package](#extending-the-package)
  - [Custom State Driver](#custom-state-driver)
  - [Custom Identity Resolver](#custom-identity-resolver)
  - [Custom Tenant Rules](#custom-tenant-rules)
  - [Custom Audit Anchor](#custom-audit-anchor)
  - [Custom SLA Actions](#custom-sla-actions)
- [Performance](#performance)
- [Testing](#testing)
- [Upgrading](#upgrading)
- [License](#license)

---

## Features

| Category | Capability |
|---|---|
| **Workflow Engine** | Multi-step sequential approvals with configurable `any` or `all` approval types |
| **Rule Engine** | Conditional triggers based on action, field value, or detail-level data |
| **Multi-Tenant** | Shared-database tenancy through `elgibor-solution/laravel-support`'s `TenantResolver` (user attribute, Gate, `X-Tenant` only when authorized) |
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
- **elgibor-solution/laravel-support** ^1.1 (installed with the package: routes, response envelope, tenancy)
- **Database** MySQL 8+ or MariaDB 10.11+ (for generated columns), or PostgreSQL 14+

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

### 2. Install

```bash
php artisan approval:install            # publishes config/approval-flow.php (kept on re-runs; --force overwrites)
```

It prints the permissions to create and the next steps (migrate, scheduler, `approvable_types`). It never
migrates or edits `.env`. `php artisan vendor:publish --tag=approval-flow-config` does the same publish.

### 3. Publish & Run Migrations

```bash
php artisan vendor:publish --tag=approval-flow-migrations
php artisan migrate
```

> **Note:** Migrations are also auto-loaded by the service provider. Publishing is optional if you need to customize them.

### 4. Identity, tenant and auth

The default `identity_resolver` is `AuthIdentityResolver`: the actor is `auth()->user()` (any guard, incl. laravel-auth / Passport) and the tenant comes from laravel-support's `TenantResolver` (see [Multi-Tenancy](#multi-tenancy)): by default the user attribute `tenant_id` (`ELGIBOR_TENANT_USER_ATTRIBUTE`, e.g. `organization_id`). Without an authenticated user every route returns 401 (fail closed); setting `identity_resolver` to `null` rejects every request. Replace it only if your actor/tenant comes from elsewhere ([custom resolver](#2-implement-the-identityresolver)).

```php
// config/approval-flow.php
'identity_resolver' => \ESolution\ApprovalFlow\Drivers\AuthIdentityResolver::class,
// .env
ELGIBOR_TENANT_USER_ATTRIBUTE=tenant_id
```

Users without a tenant value get 403 on tenant-required routes (`api_require_tenant` / `admin_require_tenant`, both on by default; turn them off for single-tenant apps). The `api` guard must exist (`auth:api` is in the default middleware); change the middleware if you use another guard.

### 5. Host model requirements

- **Status column:** `EloquentStateDriver` writes `pending_approval` / `approved` / `rejected` / `cancelled` to the column named by `default_status_field` (default `status_txt`) on the approvable model. Add that column, change the setting, or bind your own `state_driver`. `rejected` is written only when the workflow's `rejection_target` is `draft` (default) or `previous_step` / `specific_step` has no step to return to; otherwise a rejection sends the request back to that step and the column stays `pending_approval`.
- **Register approvables** in `approvable_types` with their tenant column (see [Check & Submit](#5-check--submit-approvals)).
- **Approvers:** the built-in `role` resolver reads `auth.providers.users.model` with either a `roles()` (many-to-many) or `role()` (laravel-auth, `users.roles_id`) relation, limited to the tenant when the users table has the tenant column (`elgibor.tenancy.user_attribute`).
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

The tenant of every request and job comes from `ElgiborSolution\Support\Tenancy\TenantResolver::current()`
(elgibor-solution/laravel-support, one `config/elgibor.php` `tenancy` block for all Elgibor packages):

1. inside `TenantResolver::runAs($tenant, ...)`: that tenant (the outbox and SLA commands run each row in its tenant);
2. a tenant named by the `X-Tenant` header (package routes only): used only when the user may access it, i.e.
   Gate `elgibor.tenant-access` allows it when you define one, otherwise it must equal the user's attribute;
   **anything else is 403**. Without a user it must equal the request attribute `elgibor.trusted_tenant`, which only
   your own service-auth middleware may set;
3. the trusted request attribute, if set;
4. the initialized stancl/tenancy tenant (403 if the user's own tenant differs);
5. the user's attribute (`ELGIBOR_TENANT_USER_ATTRIBUTE`, default `tenant_id`), else `null` (system level).

```php
// Let support staff open other tenants (receives the tenant key string)
Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => $user->isSupport() || $user->tenant_id === $tenantId);

'routes' => [
    'admin_require_tenant' => true,  // admin API needs a tenant
    'api_require_tenant' => true,    // approval API needs a tenant
],
```

> **Security:** `X-Tenant` is never trusted on its own and never read on your own (host) routes. The controllers and `RequireTenant` middleware read the tenant only from the `IdentityResolver`.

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
'identity_resolver' => AuthIdentityResolver::class,      // Actor = auth user, tenant = TenantResolver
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

Or use the built-in (default) `AuthIdentityResolver`, which works out of the box if your `User` model has a `tenant_id` attribute (see [Multi-Tenancy](#multi-tenancy)):

```php
'identity_resolver' => \ESolution\ApprovalFlow\Drivers\AuthIdentityResolver::class,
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

All routes are prefixed with `/api/approval` (`routes.prefix`) and use `routes.middleware`.

| Method | Endpoint | Description | Request Body |
|---|---|---|---|
| `POST` | `/check` | Check if action needs approval | `module`, `action`, `data?`, `detail_data?` |
| `POST` | `/submit` | Submit new approval request (workflow resolved server-side; needs `Approval.Requests.Create`) | `module`, `approvable_type`, `approvable_id`, `action?`, `metadata?` |
| `GET` | `/pending` | List pending tasks for current user | — |
| `POST` | `/{instanceId}/approve` | Approve a task | `task_id`, `comment?` / `reason?`, `checklist?` |
| `POST` | `/{instanceId}/reject` | Reject a task | `task_id`, `comment?` / `reason?`, `checklist?` |
| `POST` | `/{instanceId}/return` | 2.1: return to the requester for revision (step `allow_return`) | `task_id`, `reason?`, `checklist?` |
| `POST` | `/{instanceId}/resubmit` | 2.1: requester resubmits a returned request | `comment?` |
| `GET` | `/subjects/{type}/{id}` | 2.1: approval timeline of a record (`type` = `approvable_types` alias) | — |
| `GET` | `/{instanceId}/status` | Get instance status with tasks | — |
| `GET` | `/{instanceId}/history` | Get audit trail with hash verification | — |
| `POST` | `/{instanceId}/cancel` | Cancel a pending instance | `comment?` |
| `POST` | `/{instanceId}/delegate` | Delegate a task | `task_id`, `delegate_type`, `delegate_id`, `comment?` |
| `POST` | `/{instanceId}/instant/challenge` | Request instant approval challenge | — |
| `POST` | `/{instanceId}/instant/verify` | Verify challenge & approve | `challenge_id`, `response`, `comment?` |

**Headers:**

| Header | Required | Description |
|---|---|---|
| `X-Tenant` | No | Must name a tenant the user may access (Gate `elgibor.tenant-access`, else the user's own tenant); otherwise 403 |
| `X-Idempotency-Key` | No | Prevents duplicate approve/reject operations |
| `Authorization` | Yes | Token for the `api` guard (default middleware `['api', 'auth:api']`) |

### Admin API Routes

All routes are prefixed with `/api/approval-admin` (`routes.admin_prefix`), use `routes.admin_middleware`, require an authenticated user, a tenant resolved from that user, and the listed permission.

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

### Responses (`ELGIBOR_RESPONSE_ENVELOPE`)

Off by default: every endpoint answers exactly as in 1.x (`{"data": ...}`, raw paginators, `{"error": ...}` /
`{"error", "message"}` errors, Laravel's validation/404 bodies). With `ELGIBOR_RESPONSE_ENVELOPE=true` (one switch
for all Elgibor packages in the app) every route answers with laravel-support's envelope; the old body becomes `data`:

```json
{"status": 201, "message": "Created", "data": {"id": "…", "state": "pending"}, "errors": null}
{"status": 200, "message": "OK", "data": [{"id": "…"}], "errors": null, "meta": {"current_page": 1, "per_page": 20, "total": 42, "last_page": 3}}
{"status": 422, "message": "Only draft workflows can be published", "data": null, "errors": null}
{"status": 401, "message": "Unauthenticated.", "data": null, "errors": null}
{"status": 404, "message": "Not found.", "data": null, "errors": null}
```

Paginated lists (workflows, rules, checkpoints) put the items in `data` and the page info in `meta`; `PUT /settings`
answers `{"status": 200, "message": "Setting updated", "data": null, "errors": null}`; 5xx show `Server error.` unless
`app.debug`. `docs/openapi.json` documents both shapes (`anyOf`).

## Permissions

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
| `Approval.Requests.View` | 2.1: read any request's timeline (`GET /api/approval/subjects/{type}/{id}`) without being its requester or approver (`permissions.requests_view`) |

```bash
php artisan authentication:sync-permissions Approval.Requests.Create Approval.Settings.View Approval.Settings.Edit \
  Approval.Workflows.View Approval.Workflows.Create Approval.Workflows.Publish \
  Approval.Rules.View Approval.Rules.Create Approval.Rules.Activate Approval.Metrics.View Approval.AuditLogs.View \
  Approval.Requests.InstantApprove Approval.Requests.View
```

Per-step permissions (2.1 step option `permission`, e.g. `DataSales.Salesmen.ApproveHrd`) are your app's own
abilities: declare them in your module's config so `sync-permissions` finds them. Acting on such a step needs the
ability **and** an assigned task.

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

`>`, `>=`, `<`, `<=` compare plain decimal numbers exactly (bcmath; `"100000000.000000001" > "100000000"`). Any other
operand (exponent notation, dates, words, null, arrays) never matches.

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

This queries `auth.providers.users.model` via `whereHas('roles', ...)` or, if there is no `roles()` relation, `whereHas('role', ...)` (laravel-auth's single role on `users.roles_id`). When the users table has the tenant column (`elgibor.tenancy.user_attribute`, default `tenant_id`), only users of the request's tenant are returned.

### Built-in: permission and requester_superior (2.1)

Both are registered in the default `approver_resolvers` (an app that published 2.0 config adds the two lines).

| Key | Approvers | Params |
|---|---|---|
| `permission` | Users whose `TenantResolver::forUser()` is the request's tenant holding a 3-segment ability (Gate) | `permission` (else the step's `permission` option) |
| `requester_superior` | The users `ApprovalFlow::resolveSuperiorUsing()` returns for the requester whose `forUser()` is the request's tenant | none |

> **Large tenants:** without a known permission index the `permission` resolver checks every user with the Gate
> while holding the request's row lock (about 1 s for 10,000 users, see [Performance](#performance)). Two fast paths
> are detected without a dependency: spatie/laravel-permission's `permission()` scope (a permission missing in Spatie,
> or defined for another guard, means nobody) and elgibor-solution/laravel-authentication's `HasCustomRole`
> (`role.permissions`; an undefined table or column, SQLSTATE 42xxx, falls back to the scan; deadlocks and other errors propagate). The fast paths only find users holding the permission
> row: super-admins granted through `Gate::before` are not found. Otherwise register
> `ApprovalFlow::resolvePermissionHoldersUsing()`.

```php
use ESolution\ApprovalFlow\ApprovalFlow;

// AppServiceProvider::boot()
ApprovalFlow::resolveSuperiorUsing(fn (string $requesterId, ?Model $subject, ApprovalContext $ctx)
    => User::find($requesterId)?->supervisor_id);          // id, model, list of them, or null
// Optional: an indexed query instead of the default Gate scan over the tenant's users
ApprovalFlow::resolvePermissionHoldersUsing(fn (string $permission, ?string $tenantId)
    => User::permission($permission)->where('tenant_id', $tenantId)->pluck('id'));
// Optional: display names in the timeline
ApprovalFlow::resolveActorNamesUsing(fn (array $userIds) => User::whereKey($userIds)->pluck('name', 'id')->all());
// Read back (null when not registered): superiorResolver(), permissionHoldersResolver(), actorNamesResolver()
```

Resolvers that need the request implement `Contracts\ContextAwareApproverResolver`
(`resolveWithContext(array $params, ApprovalContext $context): array`); `ApprovalContext` carries `instanceId`,
`tenantId`, `requesterType`, `requesterId`, `approvableType`, `approvableId`, `step` and `subject()` (the model, loaded
once). 2.0 `ApproverResolver` implementations keep working unchanged.

Whatever the resolver, approvers positively in another tenant are dropped for a request of tenant T: an existing
user (default guard's user provider) whose `TenantResolver::forUser()` is set and differs from T, and whom
`TenantResolver::allows($user, T)` does not let in. Non-user refs, unknown users and users whose tenant cannot be
resolved are kept as in 2.0 (acting still goes through the tenant boundary). If nobody is left the request emits
`approval.needs_attention`. System-level requests (tenant null) are not filtered. When a context-aware resolver returns nobody,
the request emits `approval.needs_attention` (or goes to `fallback_approver`) instead of waiting silently.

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

## Registration Workflows (2.1)

Primitives for registration-style flows (review checklist, return/resubmit, reasons, per-step permission). All are
opt-in per workflow/step: a workflow without `options` behaves exactly as in 2.0 (see Upgrading for the 2.1 changes
that apply to every workflow).

With `enforce_service_auth` false (system jobs, some tests) the service-level checks are skipped: the per-step
`permission`, the "only the requester resubmits" rule and the assigned-approver check. The HTTP routes still answer
404 for another tenant's request.

### Step and workflow options

Stored in the JSON `options` column of `approval_workflow_steps` (and `approval_workflows` for defaults that every step
inherits). Set them through `POST /api/approval-admin/workflows` (`options`, `steps.*.options`; unknown keys are
dropped) or a seeder.

| Option | Level | Meaning |
|---|---|---|
| `key` | step | Stable key for UIs/events (default: the step order) |
| `label` | step | Display name (default: the step `name`) |
| `permission` | step | 3-segment ability required to act on the step, in addition to the assigned task (403 otherwise) |
| `checklist` | step | `[{key, label, required}]` or plain keys (required). Approve needs every required item `valid: true` |
| `allow_return` | both | Approvers may `return` the request for revision |
| `reason_required_on_reject` / `reason_required_on_return` | both | 422 (`errors.reason`) without a non-blank reason |
| `resubmit_to` | both | `returned_step` (default, config `resubmit.restart_at`) or `first_step` |
| `max_resubmits` | both | Resubmit limit per approval cycle of the record (default config `resubmit.max` = 5). The admin API refuses `0` together with `allow_return` |

Action bodies: `reason` (alias of `comment`) and `checklist` as an object keyed by item key:
`{"ktp": {"valid": false, "note": "blurred"}, "selfie": {"valid": true}}`. Unknown keys, non-boolean `valid` and
notes over 1000 characters are 422 (`errors["checklist.<key>"]`). The checklist is stored on the task
(`metadata.checklist`), in the audit log entry and in the event.

### Return for revision and resubmit

`POST /{instanceId}/return` (assigned approver, step permission) sets the instance `state` to `returned`, expires the
step's other tasks and writes config `returned_status` (default `returned`) to the record's status column. While
returned, a new `submit` for the record is refused (409 `APPROVAL_RETURNED`); the requester calls
`POST /{instanceId}/resubmit`, which restarts at the returned step (or the first step) with new tasks and sets the
status back to `pending_approval`. The requester can still `cancel` a returned request. The limit counts the record's
resubmits in its current approval cycle (its requests since the last approved or rejected one) plus requests
cancelled while returned, and a record whose last request was cancelled while returned cannot be submitted again
once it is at the limit. A record approved and later edited starts a new budget.

Error codes (envelope: `code`; legacy: `{"error": CODE, "message"}`): `APPROVAL_RETURN_NOT_ALLOWED` (422),
`APPROVAL_RESUBMIT_LIMIT` (422), `APPROVAL_NOT_RETURNED` (409), `APPROVAL_RETURNED` (409),
`APPROVAL_TASK_NOT_ACTIONABLE` (409: the task was already acted on, expired or returned, e.g. the loser of two
simultaneous approvals) and `APPROVAL_CONFLICT` (409: concurrent change, or cancelling a request that is no longer open)
on approve, reject, return, resubmit and cancel. Return, resubmit and the
timeline answer 404 for another tenant's request.

### Timeline API

`GET /api/approval/subjects/{type}/{id}`: the record's latest request, for the requester, its approvers, holders of
`Approval.Requests.View`, `read_access_admin_types`, or anyone of the tenant when `read_access_level` is `tenant`
(then every user of the tenant sees every record's approvers, reasons and checklist notes; keep `actor` when those
are sensitive).
Eight queries whatever the number of steps or actions. `allowed_actions` and `task_id` tell a UI which buttons to show
and which task to send:

```json
{"data": {
  "subject": {"type": "salesman", "id": "42"},
  "instance": {"id": "…", "state": "pending", "current_step_id": "…", "resubmit_count": 1, "max_resubmits": 5,
               "submitted_by": {"type": "user", "id": "7", "name": "Rina"}, "created_at": "…", "updated_at": "…"},
  "current_step": {"id": "…", "key": "hrd", "order": 1, "name": "Validasi HRD"},
  "steps": [{"id": "…", "key": "hrd", "order": 1, "name": "Validasi HRD", "approval_type": "any", "status": "current",
             "permission": "DataSales.Salesmen.ApproveHrd", "allow_return": true,
             "reason_required": {"reject": true, "return": true},
             "checklist": [{"key": "ktp", "label": "Foto KTP", "required": true}],
             "approvers": [{"type": "user", "id": "9", "name": "Budi", "state": "pending", "acted_at": null}]}],
  "actions": [{"seq": 2, "action": "returned", "step_id": "…", "step_key": "hrd", "task_id": "…",
               "actor": {"type": "user", "id": "9", "name": "Budi"}, "reason": "KTP blurred",
               "checklist": {"ktp": {"valid": false, "note": "blurred"}}, "created_at": "…"}],
  "allowed_actions": ["approve", "reject", "return", "cancel"],
  "task_id": "…"
}}
```

Step `status`: `waiting`, `current`, `approved`, `rejected`, `returned`. `allowed_actions` ⊆ `approve`, `reject`,
`return`, `resubmit`, `cancel`.

### Recipe: registration workflow

Salesman registration: HRD checks the documents (checklist, may return or reject with a reason), then the
requester's superior approves.

```php
// config/approval-flow.php
'approvable_types' => ['salesman' => App\Models\Salesman::class],   // status_txt + tenant_id columns

// AppServiceProvider::boot()
ApprovalFlow::resolveSuperiorUsing(fn (string $requesterId) => User::find($requesterId)?->supervisor_id);

// database/seeders/SalesmanWorkflowSeeder.php (one per tenant, or tenant_id null for all)
$wf = ApprovalWorkflow::forceCreate(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'slug' => 'salesmen',
    'name' => 'Pendaftaran Salesman', 'status' => 'active', 'rejection_target' => 'draft',
    'options' => ['max_resubmits' => 5]]);
ApprovalWorkflowStep::forceCreate(['id' => (string) Str::uuid(), 'workflow_id' => $wf->id, 'order' => 1,
    'name' => 'Validasi HRD', 'resolver_key' => 'permission', 'approval_type' => 'any', 'options' => [
        'key' => 'hrd', 'permission' => 'DataSales.Salesmen.ApproveHrd', 'allow_return' => true,
        'reason_required_on_reject' => true, 'reason_required_on_return' => true,
        'checklist' => [['key' => 'ktp', 'label' => 'Foto KTP', 'required' => true],
                        ['key' => 'selfie', 'label' => 'Foto Selfie', 'required' => true], 'nik', 'name']]]);
ApprovalWorkflowStep::forceCreate(['id' => (string) Str::uuid(), 'workflow_id' => $wf->id, 'order' => 2,
    'name' => 'Approval Admin', 'resolver_key' => 'requester_superior', 'approval_type' => 'any',
    'options' => ['key' => 'admin', 'permission' => 'DataSales.Salesmen.ApproveAdmin']]);
```

Flow over HTTP (requester submits on create with `module: salesmen`):

```text
POST /api/approval/submit                {module: salesmen, approvable_type: salesman, approvable_id: 42}
GET  /api/approval/subjects/salesman/42  -> allowed_actions + task_id for the caller
POST /api/approval/{id}/return           {task_id, reason: "KTP blurred", checklist: {ktp: {valid: false}}}
POST /api/approval/{id}/resubmit         (requester, after fixing the record)
POST /api/approval/{id}/approve          {task_id, checklist: {ktp: {valid: true}, selfie: {valid: true}, nik: {valid: true}, name: {valid: true}}}
POST /api/approval/{id}/approve          {task_id}   (superior, needs DataSales.Salesmen.ApproveAdmin)
```

Listen to `ApprovalCompleted` (activate the record, provision the user), `ApprovalRejected` / `ApprovalReturned`
(notify `$e->requesterId` with `$e->reason` and `$e->checklist`). For UI flows that must see the effect immediately,
set `events.sync` to true.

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

## Events

The outbox guarantees at-least-once delivery of approval events. Rows are written to the `approval_outbox` table in the same transaction as the change; `approval:process-outbox` dispatches each row as an event class (inside the row's tenant, `TenantResolver::runAs()`). Listeners must be idempotent on `$event->instanceId` + event class.

| Event class (`ESolution\ApprovalFlow\Events\`) | Outbox `event_type` | Trigger |
|---|---|---|
| `ApprovalSubmitted` | `approval.submitted` | New instance created |
| `ApprovalStepAdvanced` | `approval.step_advanced` | Instance moved to next step |
| `ApprovalCompleted` | `approval.completed` | All steps approved (or instant approval) |
| `ApprovalNeedsAttention` | `approval.needs_attention` | A step has no eligible approver (the requester is its only approver and no `fallback_approver` is set), or a context-aware resolver returned nobody |
| `ApprovalRejected` | `approval.rejected` | 2.1: a step was rejected (`state` `rejected`, or `pending` when `rejection_target` routed it back) |
| `ApprovalReturned` | `approval.returned` | 2.1: returned to the requester for revision (`state` `returned`) |
| `ApprovalResubmitted` | `approval.resubmitted` | 2.1: the requester resubmitted (`state` `pending`) |

All extend `ApprovalEvent` with `public readonly string $instanceId, $approvableType, $approvableId, $state, ?string $currentStepId, ?string $tenantId` (`tenantId` = the row's tenant, null = system level). The 2.1 action events also fill `?string $stepId, $stepKey` (the step acted on), `$actorType, $actorId`, `$reason`, `array $checklist` and `$requesterType, $requesterId` (null/empty on the 2.0 events). Helpers: `$e->instance()` and `$e->subject()` (the record, for registered types). `ApprovalEvent::TYPES` lists the 2.0 types, `ApprovalEvent::ACTION_TYPES` the 2.1 ones, `ApprovalEvent::allTypes()` both. Laravel matches listeners by class (not parent class), so listen to each class you need (`Event::listen(ApprovalEvent::class, ...)` and string/wildcard listeners such as `approval.*` never fire):

```php
Event::listen(ApprovalCompleted::class, function (ApprovalCompleted $e) {
    // $e->approvableType, $e->approvableId, $e->state ...
});
```

Synchronous listeners run inside the row's tenant. A queued listener (`ShouldQueue`) runs later in a worker, where the tenant is never taken from the auth guard, so restore it from the event:

```php
public function handle(ApprovalCompleted $e): void
{
    app(\ElgiborSolution\Support\Tenancy\TenantResolver::class)->runAs($e->tenantId, fn () => $this->sync($e));
}
```

A row with an unknown `event_type` or a malformed payload is marked `failed` without retry.

### Configuration

```php
'outbox' => [
    'enabled'              => true,
    'max_attempts'         => 3,
    'retry_delay_seconds'  => 60,
    'lease_seconds'        => 300,
],
'events' => [
    'sync' => false,   // 2.1: true = dispatch in-process right after commit (no worker wait)
],
```

With `events.sync` the outbox row is still written (claimed with a lease) and marked delivered after the listeners
ran; a listener exception is reported, never fails the request, and the worker retries the row once the lease
expires (`approval:process-outbox --recover`). With `outbox.enabled` false and sync on, events dispatch directly.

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
| `approval:install` | Publish the config and print the setup steps (`--force` overwrites) |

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

### Custom Tenant Rules

Tenancy is laravel-support's `TenantResolver` (no package-specific contract): define the Gate
`elgibor.tenant-access`, change `config/elgibor.php` `tenancy`, or bind your own `TenantResolver` class
(`elgibor.tenancy.resolver`). Database-per-tenant switching stays with stancl/tenancy.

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

    // Approval API; swap the guard if needed, e.g. 'auth:sanctum'
    'prefix' => 'api/approval',
    'middleware' => ['api', 'auth:api'],

    // Admin API; routes also get a per-route `can:` permission check
    'admin_prefix' => 'api/approval-admin',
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

## Performance

Measured on an Intel Xeon Gold 6138 (2 vCPU), PHP 8.4, `vendor/bin/phpunit tests/Performance`: the `permission`
resolver finding 20 holders among N users of one tenant.

| Users | Gate scan (SQLite / PostgreSQL 16) | role/permission query (SQLite / PostgreSQL 16) |
|---|---|---|
| 1,000 | 77 ms / 116 ms | 15 ms / 32 ms |
| 10,000 | 1,200 ms / 1,056 ms | 31 ms / 2 ms |

The scan's Gate here is in-memory; with a Gate that queries per user (laravel-authentication without the fast path)
it is slower still, and it runs inside the action's transaction. The timeline is 8 queries regardless of size
(`test_timeline_query_count_does_not_grow_with_steps_or_actions`).

---

## Testing

Run the package tests:

```bash
composer install
composer test      # PHPUnit: both envelope modes; tests/Fixtures/legacy pins the 1.x bodies byte for byte
composer analyse   # PHPStan level 5 (baseline)
composer openapi:check
```

In your app, test the API in the envelope mode you run (`config(['elgibor.responses.envelope' => true])`).
`Testing\ApprovalFake` runs the real engine with sync events captured by `Event::fake()` (throws outside tests):

```php
$fake = ApprovalFake::fake();
$this->actingAs($hrd)->postJson("/api/approval/{$id}/return", ['task_id' => $fake->taskFor($salesman, $hrd->id)->id, 'reason' => 'KTP blurred']);
$fake->assertReturned($salesman, fn (ApprovalReturned $e) => $e->reason === 'KTP blurred');
// also assertSubmitted / assertStepAdvanced / assertCompleted / assertRejected / assertResubmitted /
// assertNeedsAttention, assertNotDispatched, assertNothingDispatched, dispatched(), instanceFor()
```

The package's own suite also runs on MySQL 8.4, MariaDB 10.11 and PostgreSQL 16 (`TEST_DB_DRIVER=mysql|mariadb|pgsql` + `DB_*`), including
`tests/Concurrency` (8 approver processes on one step: an `any` step advances once, an `all` step completes once).

Format code:

```bash
./vendor/bin/pint
```

---

## Upgrading

2.0 moves routes, responses and tenancy onto `elgibor-solution/laravel-support`: `routes.api_middleware` →
`routes.middleware` (+ `prefix` / `admin_prefix`), `SharedDbTenantResolver` → `AuthIdentityResolver`,
`tenant_attribute` / `trust_tenant_header_without_user` / `tenant_resolver` removed (customized values fail loudly),
a foreign `X-Tenant` is now 403, outbox events are classes, the optional response envelope. Step-by-step diffs for
every major: [UPGRADE.md](UPGRADE.md).

2.1 needs `php artisan migrate`; changes for every workflow (approvers outside the request's tenant are dropped,
409 instead of 500 for stale/concurrent actions) are listed in [UPGRADE.md](UPGRADE.md#from-20-to-21). Run `php artisan migrate` (adds the `options` columns and the `returned` state). If you
published the config, add `permission` / `requester_superior` to `approver_resolvers`, `permissions.requests_view`,
`events`, `returned_status` and `resubmit` only if you use them (defaults apply otherwise). New outbox types
(`approval.rejected`, `.returned`, `.resubmitted`) are written; without listeners they are delivered as no-ops.

---

## License

This package is open-sourced software licensed under the [Apache License 2.0](LICENSE).
