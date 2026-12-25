<?php

use ESolution\ApprovalFlow\Drivers\EloquentStateDriver;
use ESolution\ApprovalFlow\Drivers\NullAuditAnchor;
use ESolution\ApprovalFlow\Drivers\PasswordReauthVerifier;
use ESolution\ApprovalFlow\Drivers\RoleBasedApproverResolver;
use ESolution\ApprovalFlow\Drivers\SharedDbTenantResolver;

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
    // with laravel-auth and any standard guard) and the user's tenant attribute.
    // null binds NullIdentityResolver: every HTTP request is rejected (401).
    'identity_resolver' => SharedDbTenantResolver::class,

    // User attribute holding the tenant (e.g. 'organization_id'). Also used to
    // scope RoleBasedApproverResolver when the users table has that column.
    'tenant_attribute' => 'tenant_id',

    // Accept X-Tenant when NO user is authenticated (service-to-service behind
    // your own token check). Off by default: the header is never trusted alone.
    'trust_tenant_header_without_user' => false,
    'tenant_resolver' => SharedDbTenantResolver::class,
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
        // 'permission' => PermissionApproverResolver::class,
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
    | Configure middleware stacks and tenant enforcement for package routes.
    |
    | Both stacks authenticate with the `api` guard by default. Use another
    | guard if needed, e.g. ['api', 'auth:sanctum']. EnsureAuthenticated is
    | also appended (via 'require_identity'). Every admin route additionally
    | requires the permission listed under 'permissions'.
    |
    | For SaaS multi-tenant deployments, enable api_require_tenant to ensure
    | all submissions carry tenant context (prevents null-tenant instances):
    |
    |   'api_require_tenant' => true,
    |
    */
    'routes' => [
        'enabled' => true,

        // Middleware for public approval API (/api/approval/*)
        'api_middleware' => ['api', 'auth:api'],

        // Middleware for admin API (/api/approval-admin/*)
        'admin_middleware' => ['api', 'auth:api'],

        // Require a tenant (resolved by the IdentityResolver from the authenticated user) on admin routes
        'admin_require_tenant' => true,

        // Require a resolved tenant on public API routes (SaaS hardening)
        // When true, submit/check/approve/etc. all require tenant context.
        // Set to false only for single-tenant or system-level use cases.
        'api_require_tenant' => true,

        // Require authenticated identity on all routes (defense-in-depth)
        // Rejects requests when IdentityResolver returns system/system
        'require_identity' => true,
    ],
];
