<?php

use ESolution\ApprovalFlow\Drivers\AuthIdentityResolver;
use ESolution\ApprovalFlow\Drivers\EloquentStateDriver;
use ESolution\ApprovalFlow\Drivers\NullAuditAnchor;
use ESolution\ApprovalFlow\Drivers\PasswordReauthVerifier;
use ESolution\ApprovalFlow\Drivers\PermissionApproverResolver;
use ESolution\ApprovalFlow\Drivers\RequesterSuperiorApproverResolver;
use ESolution\ApprovalFlow\Drivers\RoleBasedApproverResolver;

return [
    /*
    |--------------------------------------------------------------------------
    | Default Approval Mode
    |--------------------------------------------------------------------------
    |
    | The default behavior when no setting is found in the database.
    | Options: 'none', 'regular', 'instant'
    |
    */
    'default_mode' => 'none',

    /*
    |--------------------------------------------------------------------------
    | Table Prefix
    |--------------------------------------------------------------------------
    |
    | Prefix for all approval-related database tables.
    |
    */
    'table_prefix' => 'approval_',

    /*
    |--------------------------------------------------------------------------
    | Default Status Field
    |--------------------------------------------------------------------------
    |
    | The column name on the approvable model used to store approval status.
    |
    */
    'default_status_field' => 'status_txt',

    /*
    |--------------------------------------------------------------------------
    | Adapter Drivers
    |--------------------------------------------------------------------------
    |
    | These classes handle project-specific integrations. Override them to
    | customize how the package interacts with your application.
    |
    */
    'state_driver' => EloquentStateDriver::class,
    // Who is acting and in which tenant. The default reads auth()->user() (works
    // with laravel-auth and any standard guard); the tenant comes from
    // elgibor-solution/laravel-support's TenantResolver (config/elgibor.php
    // `tenancy`: user attribute ELGIBOR_TENANT_USER_ATTRIBUTE, Gate
    // `elgibor.tenant-access`, X-Tenant only when that check passes).
    // null binds NullIdentityResolver: every HTTP request is rejected (401).
    'identity_resolver' => AuthIdentityResolver::class,
    'audit_anchor' => NullAuditAnchor::class,

    /*
    |--------------------------------------------------------------------------
    | Service-Level Authorization
    |--------------------------------------------------------------------------
    |
    | When true (default), domain services enforce actor authorization before
    | approve/reject/cancel/delegate/read operations — even when called
    | directly from code (not just via HTTP controllers).
    |
    | Set to false for system-level jobs/commands that run without user context.
    |
    */
    'enforce_service_auth' => true,

    /*
    |--------------------------------------------------------------------------
    | Read Access Level
    |--------------------------------------------------------------------------
    |
    | Controls who can read approval instance status and history.
    |
    | 'tenant' — any user within the same tenant can read any
    |   instance in that tenant. Suitable for simple deployments.
    |
    | 'actor' (default) — enterprise least-privilege: only the submitter,
    |   approvers (past or current), and admin actor types can read an
    |   instance. Recommended for SaaS and compliance-heavy environments.
    |
    */
    'read_access_level' => 'actor',

    /*
    |--------------------------------------------------------------------------
    | Read Access Admin Actor Types
    |--------------------------------------------------------------------------
    |
    | When 'read_access_level' is 'actor', these actor types bypass the
    | actor-participation check and can read any instance within their tenant.
    |
    | Example: ['admin', 'superadmin', 'auditor']
    |
    */
    'read_access_admin_types' => [],

    /*
    |--------------------------------------------------------------------------
    | Self-Approval
    |--------------------------------------------------------------------------
    |
    | When false (default), the requester of an approval can never approve,
    | reject or instant-approve their own request, is skipped when tasks are
    | assigned, and cannot be the target of a task delegation.
    | Enforced together with 'enforce_service_auth'.
    |
    */
    'allow_self_approval' => false,

    // Assigned when the requester is the only approver of a step (e.g.
    // ['type' => 'user', 'id' => '1']). When null, the request stays pending
    // with no task and an 'approval.needs_attention' event is queued.
    'fallback_approver' => null,

    /*
    |--------------------------------------------------------------------------
    | Approvable Types
    |--------------------------------------------------------------------------
    |
    | Models that may be submitted with rule routing over HTTP (alias => class).
    | Routing data is loaded server-side from the model (ProvidesApprovalData,
    | else its attributes); client-sent `data` is never used for routing.
    | Morph-map aliases are accepted too.
    |
    | Ownership: the record's tenant column must equal the caller's tenant.
    | A model without that column is rejected (422) unless you opt out.
    |
    |   'purchase-order' => App\Models\PurchaseOrder::class,   // column tenant_id
    |   'inventory.document' => [
    |       'model' => Document::class,
    |       'tenant_column' => 'organization_id',
    |   ],
    |   'global-thing' => ['model' => Thing::class, 'tenant_scoped' => false],
    |
    */
    'approvable_types' => [],

    /*
    |--------------------------------------------------------------------------
    | Permissions (Module.Resource.Action)
    |--------------------------------------------------------------------------
    |
    | Abilities checked with Laravel's Gate (route `can:` middleware and
    | instant approval). Rename here if your app uses different names.
    |
    */
    'permissions' => [
        // Submit a request (POST /api/approval/submit). Set to null to allow any authenticated user.
        'requests_create' => 'Approval.Requests.Create',
        'settings_view' => 'Approval.Settings.View',
        'settings_edit' => 'Approval.Settings.Edit',
        'workflows_view' => 'Approval.Workflows.View',
        'workflows_create' => 'Approval.Workflows.Create',
        'workflows_publish' => 'Approval.Workflows.Publish',
        'rules_view' => 'Approval.Rules.View',
        'rules_create' => 'Approval.Rules.Create',
        'rules_activate' => 'Approval.Rules.Activate',
        'metrics_view' => 'Approval.Metrics.View',
        'audit_view' => 'Approval.AuditLogs.View',
        // Lets a user instant-approve every remaining step of a request even
        // when they are not an approver on each of those steps.
        'instant_approve' => 'Approval.Requests.InstantApprove',
        // 2.1: read any request's timeline (GET /api/approval/subjects/{type}/{id}) without being
        // its requester or one of its approvers.
        'requests_view' => 'Approval.Requests.View',
    ],

    /*
    |--------------------------------------------------------------------------
    | Instant Approval Authentication
    |--------------------------------------------------------------------------
    |
    | Configuration for the instant approval flow where approvers must
    | re-authenticate in real-time.
    |
    */
    'auth_verifier' => PasswordReauthVerifier::class,
    'challenge_ttl_seconds' => 300,     // 5 minutes
    'challenge_max_attempts' => 3,

    /*
    |--------------------------------------------------------------------------
    | Approver Resolvers (Keyed Registry)
    |--------------------------------------------------------------------------
    |
    | Each workflow step references a resolver_key to determine how approvers
    | are resolved. Register your resolvers here.
    |
    */
    'approver_resolvers' => [
        'role' => RoleBasedApproverResolver::class,
        // 2.1: users of the tenant holding resolver_params.permission (or the step's `permission` option)
        'permission' => PermissionApproverResolver::class,
        // 2.1: the requester's superior, from ApprovalFlow::resolveSuperiorUsing()
        'requester_superior' => RequesterSuperiorApproverResolver::class,
        // 'user'       => UserApproverResolver::class,
        // 'dynamic'    => DynamicApproverResolver::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | SLA Actions (Allowlisted)
    |--------------------------------------------------------------------------
    |
    | Only these action keys are allowed in SLA rules. Each maps to a class
    | implementing the SlaAction contract.
    |
    */
    'sla_actions' => [
        // 'send_reminder' => SendReminderAction::class,
        // 'auto_approve'  => AutoApproveAction::class,
        // 'escalate'      => EscalateAction::class,
        // 'block_process' => BlockProcessAction::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | SLA Action Parameter Schemas
    |--------------------------------------------------------------------------
    |
    | Validation rules for SLA action parameters. Keys must match sla_actions.
    |
    */
    'sla_action_schemas' => [
        'send_reminder' => ['max_count' => 'required|integer'],
        'block_process' => ['block_module' => 'required|string', 'block_reason' => 'required|string'],
        'escalate' => ['escalate_to_resolver_key' => 'required|string', 'escalate_to_params' => 'required|json'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbox Configuration
    |--------------------------------------------------------------------------
    |
    | Controls the outbox pattern for guaranteed notification/event delivery.
    | Uses SKIP LOCKED + lease-based claiming for at-least-once delivery.
    |
    */
    'outbox' => [
        'enabled' => true,
        'max_attempts' => 3,
        'retry_delay_seconds' => 60,
        'lease_seconds' => 300, // 5 minutes
    ],

    /*
    |--------------------------------------------------------------------------
    | Events (2.1)
    |--------------------------------------------------------------------------
    |
    | sync = false (default): events reach listeners through the outbox worker
    | (approval:process-outbox). sync = true: they are dispatched in-process
    | right after the transaction commits (for UI flows); the outbox row is
    | still written, claimed with a lease, and retried by the worker if a
    | listener throws.
    |
    */
    'events' => [
        'sync' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Return for revision / resubmit (2.1)
    |--------------------------------------------------------------------------
    |
    | returned_status: value written to the approvable's status column when an
    | approver returns the request. resubmit.max / resubmit.restart_at are the
    | defaults for the workflow/step options max_resubmits and resubmit_to
    | (returned_step | first_step).
    |
    */
    'returned_status' => 'returned',
    'resubmit' => [
        'max' => 5,
        'restart_at' => 'returned_step',
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics Configuration
    |--------------------------------------------------------------------------
    */
    'metrics' => [
        'enabled' => true,
        'snapshot_interval' => 'hourly', // 'hourly', 'daily'
    ],

    /*
    |--------------------------------------------------------------------------
    | Data Retention
    |--------------------------------------------------------------------------
    |
    | How long to keep approval data. instances_days MUST be >= logs_days
    | to preserve FK integrity (skeleton rows are kept, PII is purged).
    |
    */
    'retention' => [
        'logs_days' => 365,
        'instances_days' => 365,
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit Configuration
    |--------------------------------------------------------------------------
    */
    'audit_hash_algo' => 'sha256',
    'audit_anchor_interval' => 'daily',

    /*
    |--------------------------------------------------------------------------
    | Null-Safe Sentinel Values
    |--------------------------------------------------------------------------
    |
    | Used in generated columns for MySQL-compatible null-safe uniqueness.
    | These are resolved at migration time and baked into the DB schema.
    |
    | IMPORTANT: Changing these after migration requires a new migration.
    | Format: must match /^__[A-Z]+__$/ to avoid collision with real values.
    |
    */
    'sentinel_tenant' => '__SYSTEM__',
    'sentinel_module' => '__GLOBAL__',

    /*
    |--------------------------------------------------------------------------
    | Route Configuration
    |--------------------------------------------------------------------------
    |
    | Two sibling route groups: the approval API (prefix, middleware) and the
    | admin API (admin_prefix, admin_middleware). Set 'enabled' => false to
    | register no routes.
    |
    | Both stacks authenticate with the `api` guard by default. Use another
    | guard if needed, e.g. ['api', 'auth:sanctum']. EnsureAuthenticated is
    | also appended (via 'require_identity'). Every admin route additionally
    | requires the permission listed under 'permissions'.
    |
    | For SaaS multi-tenant deployments keep api_require_tenant on so that all
    | submissions carry tenant context (prevents null-tenant instances).
    |
    */
    'routes' => [
        'enabled' => true,

        // Approval API (/api/approval/*)
        'prefix' => 'api/approval',
        'middleware' => ['api', 'auth:api'],

        // Admin API (/api/approval-admin/*)
        'admin_prefix' => 'api/approval-admin',
        'admin_middleware' => ['api', 'auth:api'],

        // Require authenticated identity on all routes (defense-in-depth)
        // Rejects requests when IdentityResolver returns system/system
        'require_identity' => true,

        // Require a resolved tenant on approval API routes (SaaS hardening)
        // When true, submit/check/approve/etc. all require tenant context.
        // Set to false only for single-tenant or system-level use cases.
        'api_require_tenant' => true,

        // Require a tenant (resolved from the authenticated user) on admin routes
        'admin_require_tenant' => true,
    ],
];
