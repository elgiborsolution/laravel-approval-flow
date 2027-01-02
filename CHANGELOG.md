# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versioning: [SemVer](https://semver.org/).

## [2.1.1] - Unreleased

### Fixed
- Migrations failed on MySQL and PostgreSQL when the database connection has a table prefix (for example `es_`):
  the append-only triggers/rules/policies on the logs table (000007, 000015) and the single-active-version
  triggers/indexes on rules and workflows (000002, 000003) referenced the table without the connection prefix.
  Trigger, function and index names now carry the connection prefix too. The outbox `SKIP LOCKED` claim query
  had the same problem and now takes the prefix from the outbox model's connection. No action needed for apps
  without a connection prefix.
- Connections using Laravel's `mariadb` driver were treated like SQLite: migrations skipped the append-only and
  single-active-version triggers, the outbox claimed rows without `SKIP LOCKED`, and the audit anchoring /
  retention services did not set their MySQL session flags. `mariadb` is now handled like `mysql` everywhere.
  Databases already migrated with the `mariadb` driver do not get the triggers retroactively (migrations do not
  re-run); fresh migrations do.

### Upgrading
- If you tried 2.1.0 on a `mysql` connection with a table prefix, migration 000002 failed after creating its table
  and was never recorded, so a leftover `<connection prefix><table_prefix>rules` table (for example
  `es_approval_rules`) blocks the re-run with "table already exists". Drop that table (it holds no data), then run
  `php artisan migrate`. PostgreSQL rolled the failed migration back, so nothing is left over there.

## [2.1.0] - 2026-12-28

Run `php artisan migrate`. See [UPGRADE.md](UPGRADE.md#from-20-to-21) for the behaviour changes below.

### Changed
- Approvers positively in another tenant (an existing user whose `TenantResolver::forUser()` is another tenant and
  whom `TenantResolver::allows()` rejects) get no task, for every resolver; nobody left → `approval.needs_attention`.
  Delegation uses the same rule instead of reading `tenant_id`.
- Delegating a closed task or on a non-delegable step answers `409 APPROVAL_TASK_NOT_ACTIONABLE` instead of 500.
- Stale or concurrent approve / reject / return / cancel / resubmit answer `409 APPROVAL_TASK_NOT_ACTIONABLE` or
  `409 APPROVAL_CONFLICT` instead of 500.
- `WorkflowEngine::approve()` / `reject()` gained `array $checklist = []`; protected `lockForAction()` and
  `enqueueOutbox()` gained trailing optional parameters.

### Added
- Workflow/step `options` (JSON columns, migration `000017`): `key`, `label`, per-step `permission` (3-segment,
  required on top of the task assignment for approve/reject/return and instant approval), review `checklist`,
  `allow_return`, `reason_required_on_reject`, `reason_required_on_return`, `resubmit_to`, `max_resubmits`. The admin
  `POST /workflows` accepts and validates them.
- Review checklist on approve/reject/return (`checklist: {key: {valid, note?}}`); approve needs every required item
  valid; stored on the task, the audit log and the event. `reason` body field (alias of `comment`), 422 when a step
  requires it.
- Return for revision (`POST /{instanceId}/return`, `WorkflowEngine::returnForRevision()`): instance state `returned`,
  record status `returned_status`; requester resubmit (`POST /{instanceId}/resubmit`, `WorkflowEngine::resubmit()`)
  at the returned or first step, limited by `max_resubmits` / `resubmit.max`. Error codes `APPROVAL_RETURN_NOT_ALLOWED`,
  `APPROVAL_RESUBMIT_LIMIT`, `APPROVAL_NOT_RETURNED`, `APPROVAL_RETURNED`.
- Events `ApprovalRejected` (`approval.rejected`), `ApprovalReturned`, `ApprovalResubmitted` with `stepId`, `stepKey`,
  `actorType`, `actorId`, `reason`, `checklist`, `requesterType`, `requesterId`; `ApprovalEvent::instance()` /
  `subject()`; `ApprovalEvent::ACTION_TYPES`, `allTypes()`.
- `events.sync`: dispatch events in-process right after commit (outbox row kept as a leased fallback).
- Requester-aware resolvers: `Contracts\ContextAwareApproverResolver` + `ApprovalContext`; built-in `permission`
  (`PermissionApproverResolver`) and `requester_superior` (`RequesterSuperiorApproverResolver`,
  `ApprovalFlow::resolveSuperiorUsing()`); `ApprovalFlow::resolvePermissionHoldersUsing()`,
  `resolveActorNamesUsing()`.
- Timeline `GET /api/approval/subjects/{type}/{id}` (`TimelineService`): steps, approvers, actions, `allowed_actions`
  and the caller's `task_id`; requester, approvers or `Approval.Requests.View` (`permissions.requests_view`);
  other tenant 404; constant query count (8).
- `ApprovalFlow::superiorResolver()`, `permissionHoldersResolver()`, `actorNamesResolver()` return the registered hooks (or null).
- `permission` resolver fast paths: spatie/laravel-permission `permission()` scope or laravel-authentication
  `role()->permissions()`, detected without a dependency; Gate scan as the fallback. Benchmark in `tests/Performance`.
- The resubmit limit counts the record's resubmits in its current approval cycle (since its last approved or rejected
  request), including requests cancelled while returned.
- `Testing\ApprovalFake`. MySQL/PostgreSQL concurrency tests (`tests/Concurrency`).

### Fixed
- MySQL: concurrent approvals of an `all` step could read a stale snapshot taken before the instance lock (duplicate
  audit `seq`, step never completing); the instance lock is now the first statement of the action transaction.

## [2.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-1x-to-20) for every change with a diff.
- Requires `elgibor-solution/laravel-support` ^1.1 (routes, response envelope, tenancy, legacy-config checks).
- Routes config: `routes.prefix` (`api/approval`), `routes.middleware` (was `routes.api_middleware`) and
  `routes.admin_prefix` (`api/approval-admin`); routes registered with `PackageRoutes::api()`. URLs, middleware and
  route names are unchanged with the defaults.
- Tenancy: `Drivers\SharedDbTenantResolver` renamed `Drivers\AuthIdentityResolver`; the tenant comes from
  laravel-support's `TenantResolver::current()`. A foreign `X-Tenant` header is now 403 (was ignored). Removed config
  `tenant_attribute` (use `ELGIBOR_TENANT_USER_ATTRIBUTE`), `trust_tenant_header_without_user` (use the
  `elgibor.trusted_tenant` request attribute) and `tenant_resolver`, and the unused `Contracts\TenantConnectionResolver`.
  Customized removed keys throw `LegacyConfigException` (HTTP, workers, scheduled commands, `route:cache`); only
  maintenance commands such as `package:discover`, `vendor:publish` and `approval:install` warn. Outside HTTP the
  tenant is never the auth guard's user: background callers use `TenantResolver::runAs()`.
- Outbox events are dispatched as classes `Events\ApprovalSubmitted`, `ApprovalStepAdvanced`, `ApprovalCompleted`,
  `ApprovalNeedsAttention` (base `ApprovalEvent`, with the row's `tenantId`) instead of string events; string and
  wildcard (`approval.*`) listeners stop firing. Unknown types and malformed payloads are marked failed without retry.
- `UnauthorizedActionException::render()` takes the request (`render(Request $request)`).
- Rule engine: `>`, `>=`, `<`, `<=` match only plain decimal operands (no float casts): null values and floats
  that stringify to exponent notation no longer match.

### Added
- Optional response envelope (`ELGIBOR_RESPONSE_ENVELOPE=true`): `{status, message, data, errors}` (+ `meta` on the
  workflow, rule and checkpoint lists) on every route, errors rendered as the envelope. Off by default: responses
  are byte-identical to 1.2.2 (golden tests in `tests/Fixtures/legacy`).
- `approval:install` command.
- `approval:process-outbox` and `approval:check-sla` run each row inside its tenant (`TenantResolver::runAs()`).
- PHPStan level 5 (baseline), money lint, README lint and the 4-cell CI matrix (PHP 8.3/8.4 × Laravel 12/13);
  dependabot, CODEOWNERS, `UPGRADE.md`.
- `docs/openapi.json` documents both response shapes.

## [1.2.2] - 2026-12-26

### Changed
- License is Apache-2.0 everywhere: `composer.json` and the LICENSE file now agree.

## [1.2.1] - 2026-12-26

### Documentation
- README / AGENTS.md: the approval mode setting key is `approval_flow`; documented the
  `PUT /api/approval-admin/settings` body and `GET` response.
- README / AGENTS.md: the status column gets `rejected` only when `rejection_target` is `draft` (or the
  previous/specific step does not exist); otherwise the request returns to that step and stays `pending_approval`.

## [1.2.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of all package routes (request bodies, responses, bearer auth, required permission per operation as `x-permission`).
- `composer openapi` (regenerate, via `tools/openapi.php` + dedoc/scramble pinned as a dev dependency) and `composer openapi:check` (fails on drift; runs in CI).
- Scramble `#[HeaderParameter]` / `#[QueryParameter]` attributes and PHPDoc summaries on controllers so the spec documents `X-Idempotency-Key` and the metrics `limit` parameter. Attributes are inert at runtime; scramble is not a runtime dependency.

## [1.1.1] - 2026-12-26

### Added
- `AGENTS.md`, `CLAUDE.md` and `llms.txt` describing install, public API, routes with abilities, config, permissions, outbox events, testing and invariants for developers and AI agents.

### Fixed
- README outbox event table now lists `approval.needs_attention`.

## [1.1.0] - 2026-12-26

### Fixed
- Audit hash chain: entries are ordered by a new per-instance `seq` column instead of `created_at` (second precision), so entries written in the same second no longer verify as tampered. The chain tail is read under a row lock on the instance, and `(instance_id, seq)` is unique, so concurrent writes cannot fork the chain. The hashed timestamp and stored `created_at` are now the same value. Existing rows keep `seq` NULL and are verified first, in `created_at` order.
- `approval:check-sla`: a failing SLA action is logged and reported instead of aborting the run; remaining actions and overdue tasks still escalate, and the command exits non-zero if any action failed. `SlaService::checkBreaches()` entries for failed actions carry an `error` key.

### Upgrading
- Run `php artisan migrate` (adds `seq` to the approval logs table).

## [1.0.1] - 2026-12-25

### Fixed
- Rule numeric operators (`>`, `>=`, `<`, `<=`, `=`, `==`, `!=`) compare plain decimal operands exactly with bcmath instead of via float, so amount thresholds no longer misroute at precision edges (long fractions, values above 2^53). Non-numeric operands keep the previous behaviour.
- `ext-bcmath` is now a declared requirement.

## [1.0.0] - 2026-12-25

### Security
- Instant approval requires `Approval.Requests.InstantApprove` or approver authority on every remaining step, and updates the host model status.
- `POST /api/approval/submit` resolves the workflow server-side, evaluating rules against data loaded from the registered, tenant-owned approvable model (`approvable_types`, `ProvidesApprovalData`), never client `data`; `WorkflowEngine::submit()` validates a supplied workflow/rule against tenant, status and module.
- Self-approval blocked by default (`allow_self_approval`): no task for the requester, no acting on own request, no delegation to the requester.
- Routes default to `['api', 'auth:api']`; admin routes require `Approval.*` permissions; admin tenant comes from the `IdentityResolver`, not `X-Tenant`.
- Admin audit verification is scoped to the caller's tenant; null-tenant admin queries no longer list every tenant's rows.

- Submit always loads the approvable through the `approvable_types` allow-list with tenant ownership (per-type `tenant_column`, explicit `tenant_scoped => false` opt-out, fail closed when the column is missing); `action` required when the module has rules; `EloquentStateDriver` only writes registered models. `Approval.Requests.Create` guards submit.
- Instant-approval challenges are bound to actor + payload; attempts counted atomically within the limit; single use under concurrency. `AuthVerifier::verify()` takes actor and payload hash.
- Delegation refuses delegates who already hold a task in the step, and delegates that are not existing users of the tenant.

- `SharedDbTenantResolver` no longer trusts `X-Tenant` without an authenticated user unless `trust_tenant_header_without_user` is enabled.
- `RoleBasedApproverResolver` limits approvers to the request's tenant (when the users table has the tenant column).

### Added
- Default `identity_resolver` = `SharedDbTenantResolver` with configurable `tenant_attribute`.
- `POST /api/approval-admin/rules/{id}/activate` (`Approval.Rules.Activate`).
- `RoleBasedApproverResolver` supports a single `role()` relation (laravel-auth `roles_id`).
- `TEST_DB_DRIVER=pgsql|mysql` to run the suite against a real database; CI runs it on MySQL 8.4 and PostgreSQL 16.

### Fixed
- PostgreSQL: the logs immutability trigger compared `json` with `IS DISTINCT FROM` (no operator), failing every allowed log update; migration 000015 replaces the function.
- Migrations run on PostgreSQL: `pending_guard` uses `||` on pgsql/sqlite; the checkpoints self-referencing FK is added after the primary key.
- Requester as a step's only approver no longer throws mid-approval: `fallback_approver` or `approval.needs_attention` event.
- Approve/reject lock the request row first and count step completion inside the lock (no lost concurrent approvals).
- Pending sibling tasks are expired when an `any` step completes or a task is rejected; tasks from a left step/earlier round can no longer be acted on.
- Reject to a specific step only accepts steps of the same workflow.
- Default-workflow lookup no longer matches other tenants' rules when the tenant is null.

### Changed
- Requires Laravel 12 or 13 (Laravel 11 dropped). `composer test` script, GitHub Actions CI. `composer.lock` no longer committed. `larastan` dev dependency removed (it was not configured or run and blocked Laravel 12/13).
