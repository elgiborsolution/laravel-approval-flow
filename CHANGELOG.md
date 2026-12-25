# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versioning: [SemVer](https://semver.org/).

## [Unreleased] - suggested 1.0.0

### Security
- Instant approval requires `Approval.Requests.InstantApprove` or approver authority on every remaining step, and updates the host model status.
- `POST /api/approval/submit` resolves the workflow server-side, evaluating rules against data loaded from the registered, tenant-owned approvable model (`approvable_types`, `ProvidesApprovalData`), never client `data`; `WorkflowEngine::submit()` validates a supplied workflow/rule against tenant, status and module.
- Self-approval blocked by default (`allow_self_approval`): no task for the requester, no acting on own request, no delegation to the requester.
- Routes default to `['api', 'auth:api']`; admin routes require `Approval.*` permissions; admin tenant comes from the `IdentityResolver`, not `X-Tenant`.
- Admin audit verification is scoped to the caller's tenant; null-tenant admin queries no longer list every tenant's rows.

- Submit always loads the approvable through the `approvable_types` allow-list with tenant ownership (per-type `tenant_column`, explicit `tenant_scoped => false` opt-out, fail closed when the column is missing); `action` required when the module has rules; `EloquentStateDriver` only writes registered models. `Approval.Requests.Create` guards submit.
- Instant-approval challenges are bound to actor + payload; attempts counted atomically within the limit; single use under concurrency. `AuthVerifier::verify()` takes actor and payload hash.
- Delegation refuses delegates who already hold a task in the step, and delegates that are not existing users of the tenant.

### Fixed
- Requester as a step's only approver no longer throws mid-approval: `fallback_approver` or `approval.needs_attention` event.
- Approve/reject lock the request row first and count step completion inside the lock (no lost concurrent approvals).
- Pending sibling tasks are expired when an `any` step completes or a task is rejected; tasks from a left step/earlier round can no longer be acted on.
- Reject to a specific step only accepts steps of the same workflow.
- Default-workflow lookup no longer matches other tenants' rules when the tenant is null.

### Changed
- Requires Laravel 12 or 13 (Laravel 11 dropped). `composer test` script, GitHub Actions CI. `composer.lock` no longer committed. `larastan` dev dependency removed (it was not configured or run and blocked Laravel 12/13).
