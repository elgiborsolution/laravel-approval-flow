# e-solution/laravel-approval-flow

Database-driven, multi-tenant approval workflow engine for Laravel (rules → workflows → steps → tasks, delegation, instant approval, SLA, tamper-evident audit log, outbox events).

## Install

```bash
composer require e-solution/laravel-approval-flow
php artisan vendor:publish --tag=approval-flow-config       # config/approval-flow.php
php artisan vendor:publish --tag=approval-flow-migrations   # optional, only to customize
php artisan migrate
```

- Migrations are **auto-loaded** by the service provider (`loadMigrationsFrom`); publishing is optional.
- Requires PHP ^8.3, `ext-bcmath`, Laravel 12/13. No env variables; everything is in `config/approval-flow.php`.
- Must be true in the host app: an `api` auth guard (default route middleware is `['api', 'auth:api']`), users carrying the tenant in the `tenant_attribute` column (default `tenant_id`), approvable models with the `default_status_field` column (default `status_txt`) registered in `approvable_types`.
- Schedule `approval:process-outbox`, `approval:check-sla`, `approval:anchor-audit`, `approval:metrics-snapshot`, `approval:purge-retained` (see README "Scheduler Setup").

## Public API

- `Services\WorkflowEngine` (singleton), main entry point:
  - `checkApprovalRequired(string $module, string $action, array $data = [], array $detailData = [], ?string $tenantId = null): array` → `['required' => bool, 'mode' => ..., 'rule_id'?, 'workflow_id'?]`
  - `submit(string $module, string $approvableType, string $approvableId, ?string $workflowId = null, ?string $ruleId = null, array $metadata = [], ?string $tenantId = null): ApprovalInstance`
  - `approve(string $taskId, ?string $comment = null, ?string $idempotencyKey = null, ?string $tenantId = null): ApprovalTask`, `reject(...)` (same signature)
  - `cancel(string $instanceId, ?string $comment = null)`, `getStatus(string $instanceId): array`, `getPendingTasks(string $actorType, string $actorId, ?string $tenantId = null): Collection`
- Other services: `DelegationService`, `InstantApprovalService`, `SlaService`, `AuditService` (hash chain), `AuthorizationService`, `OutboxProcessor`, `MetricsService`, `RetentionService`, `ConfigResolver`, `RuleEngine`.
- Trait `Traits\HasApprovalFlow` for approvable models: `approvalInstances()`, `pendingApproval()`, `hasPendingApproval()`, `latestApproval()`.
- Contracts (bind via config): `IdentityResolver` (actor type/id + tenant), `ApprovableStateDriver` (get/set host model status), `ApproverResolver` (`resolve(array $params, ?string $tenantId)`), `AuthVerifier` (instant-approval challenge), `AuditAnchor`, `SlaAction`, `TenantConnectionResolver`, `ProvidesApprovalData` (model supplies rule data), `RuleEvaluator`.
- Default drivers: `SharedDbTenantResolver`, `EloquentStateDriver`, `RoleBasedApproverResolver` (key `role`), `PasswordReauthVerifier`, `NullAuditAnchor`, `NullIdentityResolver` (rejects all).

### Routes (`routes.enabled`, default true)

OpenAPI 3.1 spec: `docs/openapi.json` (request bodies, responses, `x-permission` per operation, bearer auth).

Public: prefix `/api/approval`, middleware `routes.api_middleware` + `EnsureAuthenticated` (if `require_identity`) + `RequireTenant` (if `api_require_tenant`).
Admin: prefix `/api/approval-admin`, middleware `routes.admin_middleware` + `EnsureAuthenticated` + `RequireTenant` (if `admin_require_tenant`).

| Method | Path | Ability | Purpose |
|---|---|---|---|
| POST | /api/approval/check | — | Does module+action need approval |
| POST | /api/approval/submit | Approval.Requests.Create | Submit a request (routing data loaded server-side) |
| GET | /api/approval/pending | — | Caller's pending tasks |
| POST | /api/approval/{instanceId}/approve | — (assigned approver) | Approve task |
| POST | /api/approval/{instanceId}/reject | — (assigned approver) | Reject task |
| GET | /api/approval/{instanceId}/status | — (`read_access_level`) | Instance + tasks |
| GET | /api/approval/{instanceId}/history | — (`read_access_level`) | Audit trail + chain check |
| POST | /api/approval/{instanceId}/cancel | — (service auth) | Cancel pending instance |
| POST | /api/approval/{instanceId}/delegate | — (assigned approver) | Delegate a task |
| POST | /api/approval/{instanceId}/instant/challenge | same as verify | Start re-auth challenge |
| POST | /api/approval/{instanceId}/instant/verify | Approval.Requests.InstantApprove, or approver of every remaining step (`AuthorizationService::authorizeInstantApproval`) | Approve all remaining steps |
| GET | /api/approval-admin/settings | Approval.Settings.View | Read mode settings |
| PUT | /api/approval-admin/settings | Approval.Settings.Edit | Update settings |
| GET | /api/approval-admin/workflows | Approval.Workflows.View | List workflows |
| POST | /api/approval-admin/workflows | Approval.Workflows.Create | Create draft workflow |
| GET | /api/approval-admin/workflows/{id} | Approval.Workflows.View | Show workflow |
| POST | /api/approval-admin/workflows/{id}/publish | Approval.Workflows.Publish | Draft → active |
| GET | /api/approval-admin/rules | Approval.Rules.View | List rules |
| POST | /api/approval-admin/rules | Approval.Rules.Create | Create draft rule |
| POST | /api/approval-admin/rules/{id}/activate | Approval.Rules.Activate | Draft → active |
| GET | /api/approval-admin/metrics | Approval.Metrics.View | Metrics history |
| GET | /api/approval-admin/audit/verify | Approval.AuditLogs.View | Verify hash chain |
| GET | /api/approval-admin/audit/checkpoints | Approval.AuditLogs.View | List checkpoints |

Settings API: the approval mode is stored under key **`approval_flow`** (`ConfigResolver::resolveMode` reads only that
key). `PUT /api/approval-admin/settings` body: `{"key": "approval_flow", "value": "none|regular|instant", "module": "<optional>"}`
— written for the caller's tenant (tenant-global, or tenant+module when `module` is set). `key`/`value` are only
validated as strings: any other key is stored but ignored for the mode, and an unknown mode value resolves to `none`.
`GET /api/approval-admin/settings` returns `{"data": {"mode": "..."}}`, the tenant-global mode (no module).

Rejection: the approvable's status column gets `rejected` (instance `state` = `rejected`) only when the workflow's
`rejection_target` is `draft` (default), or when `previous_step` / `specific_step` has no target step to return to.
Otherwise the instance stays `pending` (status column unchanged, `pending_approval`) and new tasks are created for
the previous/specified step.

Abilities come from `config('approval-flow.permissions.*')`; setting `permissions.requests_create` to null drops the guard on submit.

## Config (`config/approval-flow.php`)

- `default_mode` — `none` / `regular` / `instant` when no DB setting with key `approval_flow` exists.
- `table_prefix`, `default_status_field` — table prefix; host model status column.
- `state_driver`, `identity_resolver`, `tenant_resolver`, `audit_anchor`, `auth_verifier` — driver classes.
- `tenant_attribute`, `trust_tenant_header_without_user` — user tenant column; accept `X-Tenant` only when no user (default false).
- `enforce_service_auth` — services check the actor even outside HTTP (default true).
- `read_access_level` (`actor` default / `tenant`), `read_access_admin_types`.
- `allow_self_approval` (false), `fallback_approver` (null).
- `approvable_types` — alias => class or `['model', 'tenant_column', 'tenant_scoped']`.
- `permissions` — ability names (below).
- `challenge_ttl_seconds`, `challenge_max_attempts` — instant-approval challenge.
- `approver_resolvers`, `sla_actions`, `sla_action_schemas` — keyed allow-lists.
- `outbox` (`enabled`, `max_attempts`, `retry_delay_seconds`, `lease_seconds`), `metrics`, `retention` (`logs_days`, `instances_days`).
- `audit_hash_algo`, `audit_anchor_interval`, `sentinel_tenant`, `sentinel_module` (must match `/^__[A-Z_]+__$/`, validated at boot).
- `routes` — `enabled`, `api_middleware`, `admin_middleware`, `admin_require_tenant`, `api_require_tenant`, `require_identity`.

## Permissions

`Approval.Requests.Create`, `Approval.Settings.View`, `Approval.Settings.Edit`, `Approval.Workflows.View`, `Approval.Workflows.Create`, `Approval.Workflows.Publish`, `Approval.Rules.View`, `Approval.Rules.Create`, `Approval.Rules.Activate`, `Approval.Metrics.View`, `Approval.AuditLogs.View`, `Approval.Requests.InstantApprove`.

Checked via route `can:` middleware, plus `Gate::allows` for `instant_approve` in `AuthorizationService`. laravel-auth v2 resolves them via `Gate::before`; otherwise define Gates.

## Events

No event classes. State changes write rows to the `approval_outbox` table inside the same transaction; `approval:process-outbox` dispatches them as **string events** `event($eventType, $payload)` (at-least-once: SKIP LOCKED + lease, retried up to `outbox.max_attempts`; listeners must be idempotent, key on `instance_id` + event).

| Event | When |
|---|---|
| `approval.submitted` | Instance created |
| `approval.step_advanced` | Instance moved to next step |
| `approval.completed` | All steps approved (incl. instant approval) |
| `approval.needs_attention` | Step has no eligible approver (requester is the only one, no `fallback_approver`) |

Payload: `instance_id`, `approvable_type`, `approvable_id`, `state`, `current_step_id`. Disabled entirely when `outbox.enabled` is false. No webhooks/callbacks.

## Testing in apps

No fake yet. Use Orchestra Testbench / the app's DB with the real migrations, set `approval-flow.enforce_service_auth` false (or `actingAs` a tenant user), and grant abilities with `Gate::before`/`Gate::define`. Assert on `ApprovalInstance`/`ApprovalTask` rows and `ApprovalOutbox` entries, or call `OutboxProcessor`/`approval:process-outbox` under `Event::fake(['approval.completed'])`. See `tests/TestCase.php` for a working config baseline.

## Invariants (do not break)

- Permissions are 3-segment `Module.Resource.Action`, read from config — never hard-code them in routes.
- Tenant comes from the `IdentityResolver` (authenticated user), never from a raw `X-Tenant` header (only when no user and `trust_tenant_header_without_user`).
- Fail closed: no identity → 401; no tenant on tenant-required routes → 403.
- Routing data for submit is loaded server-side from the model; client `data` is never used for routing.
- `approval_logs` is append-only (`AppendOnlyGuard`); deletes only via `RetentionService`. Hash chain ordered by per-instance `seq`, tail read under instance row lock.
- State-changing actions run in `DB::transaction` with `lockForUpdate`; approve/reject honour idempotency keys (24h).
- Rule numeric comparisons use bcmath, never float.
- No self-approval unless `allow_self_approval`.
- Released migrations are immutable: schema changes need a new, rerun-safe migration. Sentinel values are baked into generated columns.

## Working on this repo

- `composer test` (PHPUnit; `tests/Unit`, `tests/Feature`, base `tests/TestCase.php`), `composer format` (Pint), `composer validate --strict`, `composer audit`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- CI (`.github/workflows/ci.yml`): PHP 8.3/Laravel 12 and PHP 8.4/Laravel 13 on SQLite, plus a database job.
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer, tags without prefix (`1.1.0`). Breaking change → next major.
