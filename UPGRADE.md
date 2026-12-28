# Upgrade guide

## From 2.0 to 2.1

A minor release: no config or API is removed, but a few behaviours change for every workflow and subclasses of the
engine need new parameters. Run `php artisan migrate` (migration `000017` adds nullable `options` JSON columns to
`approval_workflows` / `approval_workflow_steps` and allows the state `returned` on instances and tasks; on SQLite it
rewrites the `state` CHECK constraint in place and fails with a clear message on builds with
`SQLITE_DBCONFIG_DEFENSIVE`).

### Behaviour changes for every workflow
- **Approvers in another tenant are dropped.** For a request with a tenant, an existing user whose
  `TenantResolver::forUser()` is another tenant and whom `TenantResolver::allows()` does not let in gets no task
  (if nobody is left the request emits `approval.needs_attention`). Users without a tenant, unknown users and
  non-user refs are kept as before. Delegation uses the same rule.
- Delegating a task that is no longer pending, or on a step with `can_delegate` false, answers
  `409 APPROVAL_TASK_NOT_ACTIONABLE` instead of 500.
- **Stale or concurrent actions answer 409, not 500.** Approve / reject / return on a task that is no longer pending:
  `409 APPROVAL_TASK_NOT_ACTIONABLE`; concurrent modification, or cancelling a request that is not open:
  `409 APPROVAL_CONFLICT` (`Exceptions\ApprovalActionException`, still a `RuntimeException`).
- Rejections also write an `approval.rejected` outbox row (delivered as a no-op without listeners). Listeners that
  iterate `ApprovalEvent::TYPES` still get the 2.0 four (`ApprovalEvent::allTypes()` includes the new ones).

### Subclasses of `Services\WorkflowEngine`
Add the new trailing parameters to your overrides:

```diff
-public function approve(string $taskId, ?string $comment = null, ?string $idempotencyKey = null, ?string $tenantId = null): ApprovalTask
+public function approve(string $taskId, ?string $comment = null, ?string $idempotencyKey = null, ?string $tenantId = null, array $checklist = []): ApprovalTask
 // reject(): same change
-protected function lockForAction(string $taskId, ?string $idempotencyKey, ?string $tenantId): array
+protected function lockForAction(string $taskId, ?string $idempotencyKey, ?string $tenantId, ?string $instanceId = null): array
-protected function enqueueOutbox(ApprovalInstance $instance, string $eventType, ?string $tenantId): void
+protected function enqueueOutbox(ApprovalInstance $instance, string $eventType, ?string $tenantId, array $extra = []): void
```

### Config
If you published `config/approval-flow.php`, copy only what you use:

```diff
 'approver_resolvers' => [
     'role' => RoleBasedApproverResolver::class,
+    'permission' => \ESolution\ApprovalFlow\Drivers\PermissionApproverResolver::class,
+    'requester_superior' => \ESolution\ApprovalFlow\Drivers\RequesterSuperiorApproverResolver::class,
 ],
 'permissions' => [
     ...
+    'requests_view' => 'Approval.Requests.View',
 ],
+'events' => ['sync' => false],
+'returned_status' => 'returned',
+'resubmit' => ['max' => 5, 'restart_at' => 'returned_step'],
```

Workflows using `requester_superior` need `ApprovalFlow::resolveSuperiorUsing()`; the admin API refuses to create or
publish them without it, and at runtime a missing callback is reported and the request flagged
(`approval.needs_attention`).

## From 1.x to 2.0

Requires elgibor-solution/laravel-support ^1.1, PHP ^8.3, Laravel 12 or 13.

Customized removed keys throw `LegacyConfigException` until they are moved: on HTTP requests, in queue workers,
scheduled commands (`approval:process-outbox`, `approval:check-sla`), `route:cache`/`optimize`/`config:cache` and
`migrate`. Only maintenance commands (`package:discover`, `vendor:publish`, `config:clear`, `cache:clear`,
`optimize:clear`, `route:clear`, `about`, `list`, `help`) and this package's own `approval:install` warn instead, so
you can fix the config. Any other `*:install` (e.g. `passport:install`) throws.
Untouched values from an old published config (same as the 1.x defaults) are ignored.

### Config: routes

The route prefixes moved into config (same defaults, same URLs, middleware and route names):

```diff
 'routes' => [
     'enabled' => true,
-    'api_middleware' => ['api', 'auth:api'],
+    'prefix' => 'api/approval',
+    'middleware' => ['api', 'auth:api'],
+    'admin_prefix' => 'api/approval-admin',
     'admin_middleware' => ['api', 'auth:api'],
     'admin_require_tenant' => true,
     'api_require_tenant' => true,
     'require_identity' => true,
 ],
```

A 1.x published `config/approval-flow.php` replaces the whole `routes` array, so it has no `prefix`: the app then
throws `LegacyConfigException` by the rules above (so `route:cache` cannot cache a route table without the approval
routes); maintenance commands warn and register no approval routes. Republish
with `php artisan approval:install --force` (it only warns about the old config, then overwrites it with the 2.0
file; re-apply your customizations) or apply the diff.

### Config: tenancy

```diff
-'identity_resolver' => SharedDbTenantResolver::class,
-'tenant_attribute' => 'organization_id',
-'trust_tenant_header_without_user' => false,
-'tenant_resolver' => SharedDbTenantResolver::class,
+'identity_resolver' => \ESolution\ApprovalFlow\Drivers\AuthIdentityResolver::class,
```

```diff
# .env (only when the user attribute is not tenant_id)
+ELGIBOR_TENANT_USER_ATTRIBUTE=organization_id
```

- `Drivers\SharedDbTenantResolver` is renamed `Drivers\AuthIdentityResolver` (no alias). An old published config that
  still names `SharedDbTenantResolver` fails on the first request with "Target class ... does not exist".
- `tenant_attribute` → `ELGIBOR_TENANT_USER_ATTRIBUTE` / `config('elgibor.tenancy.user_attribute')` (also used by
  `RoleBasedApproverResolver` to scope approvers).
- `trust_tenant_header_without_user` is removed: service-to-service calls without a user name their tenant through
  the request attribute `elgibor.trusted_tenant`, set by your own service-auth middleware (never from client input):

  ```php
  $request->attributes->set(\ElgiborSolution\Support\Tenancy\DefaultTenantResolver::TRUSTED_ATTRIBUTE, $tenantId);
  ```
- `tenant_resolver` and `Contracts\TenantConnectionResolver` are removed (the binding was never used).

### Tenancy behaviour

- An `X-Tenant` header naming another tenant is now **403** (1.x logged and ignored it). Users may name another
  tenant only when the Gate allows it:

  ```php
  Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => /* support staff, multi-tenant users ... */);
  ```
- A user whose own tenant differs from the initialized stancl/tenancy tenant gets 403 (1.x used the user's tenant).
- `approval:process-outbox` and `approval:check-sla` run each row inside its tenant (`TenantResolver::runAs()`), so
  listeners and SLA actions see that tenant from the `IdentityResolver` / `TenantResolver`.
- Outside an HTTP request the tenant is never taken from the auth guard's user (`Auth::setUser()` in a job is not a
  tenant): your own jobs and commands that call the approval services wrap the work in
  `app(TenantResolver::class)->runAs($tenantId, fn () => ...)`.

### Events

Outbox rows are dispatched as event classes instead of string events (rows and `event_type` values are unchanged):

```diff
-Event::listen('approval.completed', function (array $payload) {
-    $id = $payload['instance_id'];
+use ESolution\ApprovalFlow\Events\ApprovalCompleted;
+
+Event::listen(ApprovalCompleted::class, function (ApprovalCompleted $event) {
+    $id = $event->instanceId;
 });
```

| `event_type` | Class |
|---|---|
| `approval.submitted` | `ApprovalSubmitted` |
| `approval.step_advanced` | `ApprovalStepAdvanced` |
| `approval.completed` | `ApprovalCompleted` |
| `approval.needs_attention` | `ApprovalNeedsAttention` |

Payload keys map to properties: `instance_id` → `instanceId`, `approvable_type` → `approvableType`,
`approvable_id` → `approvableId`, `state`, `current_step_id` → `currentStepId`, plus the row's `tenantId` (null =
system level). Listeners run synchronously inside that tenant; a queued listener runs later in a worker, so it wraps
its work in `app(TenantResolver::class)->runAs($event->tenantId, fn () => ...)`. A row with an unknown type or a
malformed payload is marked `failed` without retry.

- String listeners stop firing, including wildcards: `Event::listen('approval.*', ...)` and
  `Event::listen('approval.completed', ...)` receive nothing in 2.0.
- Listen to the concrete classes. `Event::listen(ApprovalEvent::class, ...)` never fires (Laravel matches listeners by
  class and interface, not parent class); to catch all four, pass `array_values(ApprovalEvent::TYPES)`.

### Rule engine

`>`, `>=`, `<`, `<=` no longer cast operands to float: they match only when both sides are plain decimal numbers
(compared exactly with bcmath). Rules that compared dates, exponent notation or other non-numeric values with these
operators no longer match; store such values as plain numbers. In particular:

- A null or missing value never matches (1.x cast null to 0, so `null < 100` matched).
- PHP floats are compared by their string form; large ones (about 1e14 and up) and tiny ones (below 1e-4) become
  exponent notation (`1.0E+20`) and never match. Pass amounts as decimal strings or ints.

### Commands

New `php artisan approval:install` (publishes the config, prints permissions and next steps; `--force` overwrites).

### Responses (optional)

Unchanged by default. With `ELGIBOR_RESPONSE_ENVELOPE=true`:

```diff
-{"data": {"id": "…", "state": "pending"}}
+{"status": 201, "message": "Created", "data": {"id": "…", "state": "pending"}, "errors": null}
-{"current_page": 1, "data": [ … ], "first_page_url": "…", …, "total": 42}
+{"status": 200, "message": "OK", "data": [ … ], "errors": null, "meta": {"current_page": 1, "per_page": 20, "total": 42, "last_page": 3}}
-{"error": "Only draft workflows can be published"}
+{"status": 422, "message": "Only draft workflows can be published", "data": null, "errors": null}
-{"error": "Authentication required", "message": "…"}
+{"status": 401, "message": "Unauthenticated.", "data": null, "errors": null}
-{"message": "Setting updated"}
+{"status": 200, "message": "Setting updated", "data": null, "errors": null}
```

Validation errors keep `message` + `errors`; 404s say `Not found.` (never the model class); 5xx say `Server error.`
unless `app.debug`. `UnauthorizedActionException` thrown from your own routes keeps its 1.x body.

### Exceptions

`UnauthorizedActionException::render()` now takes the request: `render(Request $request): JsonResponse`. Subclasses
that override it must add the parameter; code that calls `render()` directly must pass the request.


## From 0.x to 1.0 (security hardening)

- **Laravel 12/13 only.** Laravel 11 is dropped (security advisories).
- **Identity resolver:** the default is now `SharedDbTenantResolver` (reads `auth()->user()` and the `tenant_attribute`, default `tenant_id`). If you published the old config with `'identity_resolver' => null`, set it, or every HTTP request is rejected with 401. `X-Tenant` without an authenticated user is ignored unless `trust_tenant_header_without_user` is true.
- **Role resolver** now limits approvers to the request's tenant when the users table has the `tenant_attribute` column.
- **Register approvables:** list every submittable model in `approvable_types` (or your morph map); set `tenant_column` when it is not `tenant_id`, or `'tenant_scoped' => false` to opt out. Submit rejects unregistered types (422) and other tenants' records (404), and `EloquentStateDriver` no longer writes status to unregistered models (programmatic callers such as laravel-inventory must register their morph class too). Grant `Approval.Requests.Create` to submitters.
- **`AuthVerifier::verify()` signature** is now `verify($challengeId, $response, $actorType, $actorId, $payloadHash)`; custom verifiers must check the challenge belongs to that actor and payload.
- **Delegation** only to existing users of the request's tenant who have no task in the step yet.
- **Routes require auth by default:** `api_middleware` and `admin_middleware` default to `['api', 'auth:api']`. Set your guard in the published config if you use another one.
- **Admin permissions:** every admin route now requires a permission (see [README Permissions](README.md#permissions)). Create them and grant them to admin roles before deploying.
- **Tenant from the user:** the admin API and `RequireTenant` no longer read `X-Tenant`; the tenant comes from your `IdentityResolver`. Users without a resolvable tenant get 403 on tenant-required routes.
- **`POST /api/approval/submit` ignores `workflow_id` / `rule_id`.** Send `action` to route by rules; routing data comes from the approvable model (register it in `approvable_types`, optionally implement `ProvidesApprovalData`). Client `data` is not used. `WorkflowEngine::submit()` still accepts them but rejects workflows/rules from another tenant, inactive workflows, and rule/workflow/module mismatches (HTTP 422).
- **No self-approval by default** (`allow_self_approval => false`): the requester gets no task, cannot act on or be delegated a task of their own request. If the requester is a step's only approver, `fallback_approver` gets the task, else the request waits (pending, no task) with an `approval.needs_attention` event.
- **Instant approval** is limited to `Approval.Requests.InstantApprove` holders or approvers of every remaining step, and now sets the host model status to `approved`.
- **State machine:** when an `any` step completes, or any task is rejected, the remaining pending tasks of the request are set to `expired`. Tasks of a step the request has left can no longer be approved/rejected.
