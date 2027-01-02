# e-solution/laravel-approval-flow

Database-driven, multi-tenant approval workflow engine for Laravel (rules → workflows → steps → tasks, delegation, instant approval, SLA, tamper-evident audit log, outbox events).

## Install

```bash
composer require e-solution/laravel-approval-flow            # pulls elgibor-solution/laravel-support ^1.1
php artisan approval:install                                 # publishes approval-flow-config, prints permissions + next steps
php artisan vendor:publish --tag=approval-flow-migrations   # optional, only to customize
php artisan migrate
```

- Migrations are **auto-loaded** by the service provider (`loadMigrationsFrom`); publishing is optional.
- Requires PHP ^8.3, `ext-bcmath`, Laravel 12/13, `elgibor-solution/laravel-support` ^1.1. No own env variables; laravel-support's `ELGIBOR_RESPONSE_ENVELOPE` (default false) and `ELGIBOR_TENANT_USER_ATTRIBUTE` (default `tenant_id`) apply.
- Must be true in the host app: an `api` auth guard (default route middleware is `['api', 'auth:api']`), users carrying the tenant in the `elgibor.tenancy.user_attribute` column (default `tenant_id`), approvable models with the `default_status_field` column (default `status_txt`) registered in `approvable_types`.
- Schedule `approval:process-outbox`, `approval:check-sla`, `approval:anchor-audit`, `approval:metrics-snapshot`, `approval:purge-retained` (see README "Scheduler Setup").

## Public API

- `Services\WorkflowEngine` (singleton), main entry point:
  - `checkApprovalRequired(string $module, string $action, array $data = [], array $detailData = [], ?string $tenantId = null): array` → `['required' => bool, 'mode' => ..., 'rule_id'?, 'workflow_id'?]`
  - `submit(string $module, string $approvableType, string $approvableId, ?string $workflowId = null, ?string $ruleId = null, array $metadata = [], ?string $tenantId = null): ApprovalInstance`
  - `approve(string $taskId, ?string $comment = null, ?string $idempotencyKey = null, ?string $tenantId = null, array $checklist = []): ApprovalTask`, `reject(...)` (same signature)
  - 2.1 note: with `enforce_service_auth` false the step permission, requester-only resubmit and assignee checks are skipped (routes still 404 other tenants).
  - 2.1: `returnForRevision(string $taskId, ?string $reason = null, array $checklist = [], ?string $idempotencyKey = null, ?string $tenantId = null): ApprovalTask`, `resubmit(string $instanceId, ?string $comment = null, ?string $tenantId = null): ApprovalInstance`, static `maxResubmits(ApprovalWorkflowStep): int`, static `resubmitCount(ApprovalInstance $instance): int` (record's current cycle: since the last approved/rejected request)
  - `cancel(string $instanceId, ?string $comment = null)`, `getStatus(string $instanceId): array`, `getPendingTasks(string $actorType, string $actorId, ?string $tenantId = null): Collection`
- `Services\TimelineService::forSubject(string $type, string $id): array` (2.1 timeline, see route below).
- 2.1 `ESolution\ApprovalFlow\ApprovalFlow` (static hooks): `resolveSuperiorUsing(?Closure fn (string $requesterId, ?Model $subject, ApprovalContext $ctx))`, `resolvePermissionHoldersUsing(?Closure fn (string $permission, ?string $tenantId))`, `resolveActorNamesUsing(?Closure fn (array $userIds): array)`, getters `superiorResolver()`, `permissionHoldersResolver()`, `actorNamesResolver()` (`?Closure`, null when unregistered), `flush()`, `toApprovers(mixed)`, const `PERMISSION_PATTERN`. `ApprovalContext` (readonly `instanceId, tenantId, requesterType, requesterId, approvableType, approvableId, step`; `subject()`).
- 2.1 step helpers on `Models\ApprovalWorkflowStep`: `option($name, $default)` (step → workflow → default), `key()`, `permission()`, `checklist()`.
- 2.1 `Support\ApproverTenancy::filter(array $refs, ?string $tenantId)`: applied in `createTasksForStep` (and instant-approval authority) to every resolver's output; drops only existing users with `forUser()` set, ≠ tenant and `allows()` false (non-user refs, unknown and tenantless users kept, as 2.0); empty → needs_attention. `strict()` (superior callback): only existing users with `forUser() === tenant`. `isForeign()` is the delegation rule.
- Other services: `DelegationService`, `InstantApprovalService`, `SlaService`, `AuditService` (hash chain), `AuthorizationService`, `OutboxProcessor`, `MetricsService`, `RetentionService`, `ConfigResolver`, `RuleEngine`.
- Trait `Traits\HasApprovalFlow` for approvable models: `approvalInstances()`, `pendingApproval()`, `hasPendingApproval()`, `latestApproval()`.
- Contracts (bind via config): `IdentityResolver` (actor type/id + tenant), `ApprovableStateDriver` (get/set host model status), `ApproverResolver` (`resolve(array $params, ?string $tenantId)`), 2.1 `ContextAwareApproverResolver extends ApproverResolver` (`resolveWithContext(array $params, ApprovalContext $context)`; empty result → needs_attention), `AuthVerifier` (instant-approval challenge), `AuditAnchor`, `SlaAction`, `ProvidesApprovalData` (model supplies rule data), `RuleEvaluator`.
- Default drivers: `AuthIdentityResolver` (actor = auth user, tenant = laravel-support `TenantResolver::current()`), `EloquentStateDriver`, `RoleBasedApproverResolver` (key `role`), 2.1 `PermissionApproverResolver` (key `permission`: users with `TenantResolver::forUser() === tenant` passing `Gate::forUser()->allows(params.permission ?? step permission)`; candidates from the app hook, a Spatie `permission()` scope (missing permission / other guard → nobody), `role.permissions` only when the model uses `ElgiborSolution\Authentication\Traits\HasCustomRole` (QueryException with SQLSTATE 42xxx → scan; DeadlockException and anything else rethrown), else a full Gate scan; fast paths miss `Gate::before` super-admins), `RequesterSuperiorApproverResolver` (key `requester_superior`; strict: only existing users with `forUser() === tenant`; no callback → `report()` + empty → needs_attention; admin create/publish refuse such workflows without the callback), `PasswordReauthVerifier`, `NullAuditAnchor`, `NullIdentityResolver` (rejects all).

### Routes (`routes.enabled`, default true)

OpenAPI 3.1 spec: `docs/openapi.json` (request bodies, responses, `x-permission` per operation, bearer auth).

Two sibling `PackageRoutes::api('approval-flow', ...)` groups (marked: envelope errors, tenant header readable):
Public: prefix `routes.prefix` (`api/approval`), middleware `routes.middleware` + `EnsureAuthenticated` (if `require_identity`) + `RequireTenant` (if `api_require_tenant`).
Admin: prefix `routes.admin_prefix` (`api/approval-admin`), middleware `routes.admin_middleware` + `EnsureAuthenticated` + `RequireTenant` (if `admin_require_tenant`).

Responses: envelope off (default) = 1.2.2 bodies byte for byte (`{data: ...}`, raw paginators, `{error}` /
`{error, message}`); on (`ELGIBOR_RESPONSE_ENVELOPE=true`) = `ApiResponse::success/created/paginated/error`, old body
in `data`, paginators → `data` + `meta`, exceptions rendered by laravel-support (`UnauthorizedActionException::render()`
envelopes itself on package routes only; `EnsureAuthenticated` / `RequireTenant` throw instead of answering).

| Method | Path | Ability | Purpose |
|---|---|---|---|
| POST | /api/approval/check | — | Does module+action need approval |
| POST | /api/approval/submit | Approval.Requests.Create | Submit a request (routing data loaded server-side) |
| GET | /api/approval/pending | — | Caller's pending tasks |
| POST | /api/approval/{instanceId}/approve | — (assigned approver) | Approve task |
| POST | /api/approval/{instanceId}/reject | — (assigned approver) | Reject task |
| POST | /api/approval/{instanceId}/return | — (assigned approver + step `permission`) | 2.1 return for revision (step `allow_return`); cross-tenant 404 |
| POST | /api/approval/{instanceId}/resubmit | — (requester) | 2.1 resubmit a returned request; cross-tenant 404 |
| GET | /api/approval/subjects/{type}/{id} | — (requester, approvers, `Approval.Requests.View`) | 2.1 timeline of a record (`type` = approvable alias); 404 unknown type / other tenant / no request |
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

2.1 (all opt-in through workflow/step JSON `options`; none set = 2.0 behaviour): step options `key`, `label`,
`permission` (3-segment, checked with `Gate::allows` on approve/reject/return and instant approval, in addition to the
task assignment), `checklist` (`[{key,label,required}]` or plain keys = required); step-or-workflow options
`allow_return`, `reason_required_on_reject`, `reason_required_on_return`, `resubmit_to` (`returned_step`|`first_step`),
`max_resubmits`. Bodies: `reason` (alias of `comment`), `checklist` `{key: {valid: bool, note?: string}}` (approve
needs every required item valid; unknown key / bad value → 422 `errors["checklist.<key>"]`); stored in task
`metadata.checklist`, the log entry `metadata.checklist` and the event. Missing reason → 422 `errors.reason`
(ValidationException). Return → instance `state` `returned` (current step kept), status column = `returned_status`;
`submit` on a returned record → 409 `APPROVAL_RETURNED`; resubmit (requester) → `pending` + new tasks at
`resubmit_to`; `APPROVAL_RESUBMIT_LIMIT` 422 (counted over the record's current cycle since its last approved/rejected request, resubmits + cancels while returned; a
record last cancelled while returned cannot be submitted again at the limit), `APPROVAL_NOT_RETURNED` 409,
`APPROVAL_RETURN_NOT_ALLOWED` 422, `APPROVAL_TASK_NOT_ACTIONABLE` 409 (task not pending / stale round),
`APPROVAL_CONFLICT` 409 (ConcurrentModificationException, cancel of a closed request)
(`Exceptions\ApprovalActionException`, laravel-support `ApiException`). Cancel accepts returned instances.
Timeline body (`data`): `subject{type,id}`, `instance{id,state,current_step_id,resubmit_count,max_resubmits,submitted_by{type,id,name},created_at,updated_at}`,
`current_step{id,key,order,name}|null`, `steps[{id,key,order,name,approval_type,status(waiting|current|approved|rejected|returned),permission,allow_return,reason_required{reject,return},checklist[],approvers[{type,id,name,state,acted_at}]}]`,
`actions[{seq,action,step_id,step_key,task_id,actor{type,id,name},reason,checklist,created_at}]`, `allowed_actions` ⊆ approve/reject/return/resubmit/cancel, `task_id`. Eight queries, constant.

## Config (`config/approval-flow.php`)

- `default_mode` — `none` / `regular` / `instant` when no DB setting with key `approval_flow` exists.
- `table_prefix`, `default_status_field` — table prefix; host model status column.
- `state_driver`, `identity_resolver`, `audit_anchor`, `auth_verifier` — driver classes.
- `enforce_service_auth` — services check the actor even outside HTTP (default true).
- `read_access_level` (`actor` default / `tenant`), `read_access_admin_types`.
- `allow_self_approval` (false), `fallback_approver` (null).
- `approvable_types` — alias => class or `['model', 'tenant_column', 'tenant_scoped']`.
- `permissions` — ability names (below); 2.1 adds `requests_view`.
- 2.1: `returned_status` (`returned`), `resubmit.max` (5), `resubmit.restart_at` (`returned_step`), `events.sync` (false: in-process dispatch after commit; row written claimed with a lease, delivered after listeners, retried by the worker if one throws).
- `challenge_ttl_seconds`, `challenge_max_attempts` — instant-approval challenge.
- `approver_resolvers`, `sla_actions`, `sla_action_schemas` — keyed allow-lists.
- `outbox` (`enabled`, `max_attempts`, `retry_delay_seconds`, `lease_seconds`), `metrics`, `retention` (`logs_days`, `instances_days`).
- `audit_hash_algo`, `audit_anchor_interval`, `sentinel_tenant`, `sentinel_module` (must match `/^__[A-Z_]+__$/`, validated at boot).
- `routes` — `enabled`, `prefix`, `middleware`, `admin_prefix`, `admin_middleware`, `require_identity`, `api_require_tenant`, `admin_require_tenant`.
- Removed in 2.0 (customized values throw `LegacyConfigException` via `LegacyConfig::assertAbsent()` in `boot()`): `routes.api_middleware`, `tenant_attribute`, `trust_tenant_header_without_user`, `tenant_resolver`.
- Tenancy rules live in laravel-support `config/elgibor.php` `tenancy` (user attribute, header, Gate `elgibor.tenant-access`, stancl).

## Permissions

`Approval.Requests.Create`, `Approval.Settings.View`, `Approval.Settings.Edit`, `Approval.Workflows.View`, `Approval.Workflows.Create`, `Approval.Workflows.Publish`, `Approval.Rules.View`, `Approval.Rules.Create`, `Approval.Rules.Activate`, `Approval.Metrics.View`, `Approval.AuditLogs.View`, `Approval.Requests.InstantApprove`, `Approval.Requests.View` (2.1).

Checked via route `can:` middleware, plus `Gate::allows` for `instant_approve` in `AuthorizationService`. laravel-auth v2 resolves them via `Gate::before`; otherwise define Gates.

## Events

State changes write rows to the `approval_outbox` table inside the same transaction; `approval:process-outbox` dispatches each row as an **event class** inside the row's tenant (`TenantResolver::runAs($row->tenant_id)`), at-least-once (SKIP LOCKED + lease, retried up to `outbox.max_attempts`; listeners must be idempotent on `instanceId` + class). Unknown `event_type` → row `failed`, no retry.

| Class (`ESolution\ApprovalFlow\Events\`) | `event_type` | When |
|---|---|---|
| `ApprovalSubmitted` | `approval.submitted` | Instance created |
| `ApprovalStepAdvanced` | `approval.step_advanced` | Instance moved to next step |
| `ApprovalCompleted` | `approval.completed` | All steps approved (incl. instant approval) |
| `ApprovalNeedsAttention` | `approval.needs_attention` | Step has no eligible approver (requester is the only one, no `fallback_approver`), or a context-aware resolver returned nobody |
| `ApprovalRejected` | `approval.rejected` | 2.1: a step was rejected (state `rejected`, or `pending` when routed back) |
| `ApprovalReturned` | `approval.returned` | 2.1: returned for revision (state `returned`) |
| `ApprovalResubmitted` | `approval.resubmitted` | 2.1: resubmitted (state `pending`) |

All extend abstract `ApprovalEvent` (`Dispatchable`; `public readonly string $instanceId, $approvableType, $approvableId, $state, ?string $currentStepId, ?string $tenantId`; `static fromOutbox(string $type, array $payload, ?string $tenantId = null): static`, `InvalidArgumentException` on unknown type or malformed payload → row failed without retry; `ApprovalEvent::TYPES` maps type → class). Listen per class (Laravel does not match parent classes). Queued listeners: `TenantResolver::runAs($event->tenantId, ...)` (the tenant is never read from the auth guard outside HTTP).
Row payload: `instance_id`, `approvable_type`, `approvable_id`, `state`, `current_step_id`; the 2.1 action events add `step_id`, `step_key`, `actor_type`, `actor_id`, `reason`, `checklist`, `requester_type`, `requester_id` (event properties `stepId, stepKey, actorType, actorId, reason, checklist, requesterType, requesterId`, optional trailing constructor args; helpers `instance()`, `subject()`). `ApprovalEvent::TYPES` = the 2.0 four; `ACTION_TYPES` = the 2.1 three; `allTypes()` = both. Disabled entirely when `outbox.enabled` is false. No webhooks/callbacks.

## Testing in apps

`Testing\ApprovalFake::fake()` (throws outside tests): sets `events.sync`, `Event::fake(allTypes())`; `taskFor($subject, $assigneeId)`, `instanceFor($subject)`, `assertSubmitted|StepAdvanced|Completed|Rejected|Returned|Resubmitted|NeedsAttention($subject, ?callable)`, `assertNotDispatched($class, ?$subject)`, `assertNothingDispatched()`, `dispatched($class, ?$subject)`. Otherwise use Orchestra Testbench / the app's DB with the real migrations, set `approval-flow.enforce_service_auth` false (or `actingAs` a tenant user), and grant abilities with `Gate::before`/`Gate::define`. Assert on `ApprovalInstance`/`ApprovalTask` rows and `ApprovalOutbox` entries, or call `OutboxProcessor`/`approval:process-outbox` under `Event::fake([ApprovalCompleted::class])`. Envelope mode: `config(['elgibor.responses.envelope' => true])`. Force a tenant with `app(TenantResolver::class)->runAs('t1', fn () => ...)`. See `tests/TestCase.php` for a working config baseline.

## Invariants (do not break)

- Permissions are 3-segment `Module.Resource.Action`, read from config — never hard-code them in routes.
- Tenant comes from the `IdentityResolver` → laravel-support `TenantResolver`; never read `X-Tenant` / body tenant for authorization in this package. Jobs/commands acting on rows use `runAs($row->tenant_id)`.
- Both envelope modes: off = byte-identical 1.2.2 responses (`tests/Feature/LegacyResponsesTest`, fixtures in `tests/Fixtures/legacy`, never re-record casually); on = the mechanical rule (old body → `data`).
- Fail closed: no identity → 401; no tenant on tenant-required routes → 403.
- Routing data for submit is loaded server-side from the model; client `data` is never used for routing.
- `approval_logs` is append-only (`AppendOnlyGuard`); deletes only via `RetentionService`. Hash chain ordered by per-instance `seq`, tail read under instance row lock.
- State-changing actions run in `DB::transaction` with `lockForUpdate`; approve/reject/return honour idempotency keys (24h). The instance row lock is the first statement of the transaction (the task→instance lookup happens before it), so MySQL REPEATABLE READ snapshots start after the lock (`tests/Concurrency`).
- 2.1 outbox rows of `ACTION_TYPES` take ids outside `Str::uuid()` (forceCreate) so 2.0 deterministic-uuid fixtures keep their ids; 2.0 response bodies must stay byte-identical (`options` is omitted from JSON while null).
- Rule numeric comparisons use bcmath, never float; ordering operators on non-decimal operands are false (money lint in CI).
- No self-approval unless `allow_self_approval`.
- Released migrations are immutable: schema changes need a new, rerun-safe migration. Sentinel values are baked into generated columns.

## Working on this repo

- `composer test` (PHPUnit; `tests/Unit`, `tests/Feature`, base `tests/TestCase.php` boots laravel-support's provider too), `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`), `vendor/bin/esol-lint readme README.md`, `vendor/bin/esol-lint money src/Services/RuleEngine.php`, `composer format` (Pint), `composer validate --strict`, `composer audit`.
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). The script boots laravel-support's provider (its Scramble extension documents the envelope); responses show both shapes (`anyOf`). Rerun after changing routes, controllers, validation rules or models.
- `tests/Concurrency` (testsuite Concurrency) runs only with `TEST_DB_DRIVER=mysql|mariadb|pgsql`: worker processes (`tests/Support/approve-worker.php`) race on one step; it migrates fresh instead of a wrapping transaction.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 × Laravel 12/13 on SQLite (openapi:check, analyse, README + money lint in the 8.4/13 cell), plus a MySQL/MariaDB/PostgreSQL job (connection prefix `es_`). Breaking changes also go into `UPGRADE.md`.
- CHANGELOG.md (Keep a Changelog) entry per change; SemVer, tags without prefix (`1.1.0`). Breaking change → next major.
