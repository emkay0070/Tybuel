<?php

use App\Domain\Platform\PlatformRole;

return [

    /*
    |--------------------------------------------------------------------------
    | Platform Governance Role Assignments
    |--------------------------------------------------------------------------
    |
    | Lists of user emails mapped to approved platform governance roles.
    | Independent of Organization membership or Provider assignments.
    |
    */

    'roles' => [
        PlatformRole::PLATFORM_OWNER => array_filter(array_map('trim', explode(',', env('PLATFORM_OWNERS', '')))),
        PlatformRole::PLATFORM_SUPER_ADMIN => array_filter(array_map('trim', explode(',', env('PLATFORM_SUPER_ADMINS', '')))),
        PlatformRole::DEVELOPER => array_filter(array_map('trim', explode(',', env('PLATFORM_DEVELOPERS', '')))),
        PlatformRole::SUPPORT => array_filter(array_map('trim', explode(',', env('PLATFORM_SUPPORT', '')))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Platform Administrative Capabilities
    |--------------------------------------------------------------------------
    |
    | Fine-grained capability matrix mapping operational permissions to roles.
    |
    */

    'capabilities' => [
        // Seeder operations
        'seeder_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
        ],
        'seeder_execution' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],

        // Platform payment and invoice management
        'invoices_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
            PlatformRole::SUPPORT,
        ],
        'invoices_verify_reject' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],
        'payment_methods_manage' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],
        'payment_methods_view_details' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],

        // Schedule migration administration
        'schedule_migration_admin' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
        ],

        // -----------------------------------------------------------------
        // PO-3: Ecosystem & Commercial Management
        //
        // Read permissions are deliberately separated from mutation
        // permissions. Ecosystem and commercial directories are read-only for
        // SUPPORT and DEVELOPER; only executive roles (owner / super admin)
        // may perform lifecycle mutations or edit the commercial catalogue.
        // Platform Owner authority never justifies unrestricted mutation.
        // -----------------------------------------------------------------

        // Ecosystem directory visibility (Organizations / Specialists / Customers)
        'ecosystem_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
            PlatformRole::SUPPORT,
        ],
        // Safe ecosystem lifecycle administration (Organization status, Specialist
        // verification review, Specialist account lifecycle). Non-destructive only.
        'ecosystem_manage' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],

        // Commercial catalogue (Plans & Packages) visibility (read)
        'plans_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
            PlatformRole::SUPPORT,
        ],
        // Commercial catalogue management (create/edit packages & entitlements)
        'plans_manage' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],

        // Unified subscription visibility across both billing domains (read)
        'subscriptions_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
            PlatformRole::SUPPORT,
        ],

        // -----------------------------------------------------------------
        // PO-4: Administrative Delegation & Governance
        //
        // These capabilities are enforced exactly like every pre-existing
        // capability: the role baseline below is the default, and a
        // database-managed delegated assignment may narrow (revoke) or widen
        // (grant) it — never beyond `platform.grantable` for that role.
        // -----------------------------------------------------------------

        // Platform Overview governance summary (administrators / system ops)
        'overview_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],

        // Reconciliation queue visibility (read). Baseline intentionally
        // mirrors the historical `invoices_view` baseline so role-based
        // administrators observe no behaviour change.
        'reconciliation_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
            PlatformRole::SUPPORT,
        ],

        // Centralised administrative audit visibility (read-only)
        'audit_logs_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
            PlatformRole::SUPPORT,
        ],

        // Administrator directory (read)
        'administrators_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],

        // Administrator appointment / role / permission / access management.
        // Owner-only by design: this is the capability that guards the
        // delegation of authority itself, so it can never be delegated.
        'administrators_manage' => [
            PlatformRole::PLATFORM_OWNER,
        ],

        // Registered system operation registry (read)
        'system_operations_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
            PlatformRole::DEVELOPER,
        ],

        // Registered system operation execution (subject to environment
        // restrictions and explicit confirmation — see `system_operations`)
        'system_operations_execute' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],

        // Platform settings (read: editable + read-only environment view)
        'platform_settings_view' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],

        // Platform settings mutation (allowlisted application settings only)
        'platform_settings_manage' => [
            PlatformRole::PLATFORM_OWNER,
            PlatformRole::PLATFORM_SUPER_ADMIN,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Permission Groups (canonical permission catalogue)
    |--------------------------------------------------------------------------
    |
    | Human-readable groupings of the capability matrix above. The workspace
    | renders these groups; enforcement always happens against the individual
    | capability keys server-side.
    |
    */

    'permission_groups' => [
        [
            'key'          => 'platform_overview',
            'label'        => 'Platform overview',
            'capabilities' => ['overview_view'],
        ],
        [
            'key'          => 'ecosystem_management',
            'label'        => 'Ecosystem management',
            'capabilities' => ['ecosystem_view', 'ecosystem_manage'],
        ],
        [
            'key'          => 'plans_packages',
            'label'        => 'Plans and packages',
            'capabilities' => ['plans_view', 'plans_manage'],
        ],
        [
            'key'          => 'subscription_visibility',
            'label'        => 'Subscription visibility',
            'capabilities' => ['subscriptions_view'],
        ],
        [
            'key'          => 'financial_visibility',
            'label'        => 'Financial visibility',
            'capabilities' => ['invoices_view'],
        ],
        [
            'key'          => 'payment_verification',
            'label'        => 'Payment verification',
            'capabilities' => ['invoices_verify_reject'],
        ],
        [
            'key'          => 'collection_accounts',
            'label'        => 'Collection account management',
            'capabilities' => ['payment_methods_manage', 'payment_methods_view_details'],
        ],
        [
            'key'          => 'reconciliation',
            'label'        => 'Reconciliation',
            'capabilities' => ['reconciliation_view'],
        ],
        [
            'key'          => 'system_operations',
            'label'        => 'System operations',
            'capabilities' => [
                'seeder_view',
                'seeder_execution',
                'system_operations_view',
                'system_operations_execute',
                'schedule_migration_admin',
            ],
        ],
        [
            'key'          => 'audit_visibility',
            'label'        => 'Audit visibility',
            'capabilities' => ['audit_logs_view'],
        ],
        [
            'key'          => 'platform_administration',
            'label'        => 'Platform administration',
            'capabilities' => [
                'administrators_view',
                'administrators_manage',
                'platform_settings_view',
                'platform_settings_manage',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Grantable Capabilities per delegated role
    |--------------------------------------------------------------------------
    |
    | Approved role boundaries: a database-managed assignment may only be
    | granted a capability that appears in this list for its role. Anything
    | absent (notably `administrators_manage`) can never be delegated, which
    | is what prevents privilege escalation through the delegation workspace.
    |
    */

    'grantable' => [
        PlatformRole::PLATFORM_SUPER_ADMIN => [
            'overview_view',
            'reconciliation_view',
            'audit_logs_view',
            'system_operations_view',
            'system_operations_execute',
            'platform_settings_view',
            'platform_settings_manage',
            'administrators_view',
        ],
        PlatformRole::DEVELOPER => [
            'overview_view',
            'reconciliation_view',
            'audit_logs_view',
            'system_operations_view',
            'system_operations_execute',
            'ecosystem_view',
            'ecosystem_manage',
            'plans_view',
            'plans_manage',
            'subscriptions_view',
            'invoices_view',
            'invoices_verify_reject',
            'payment_methods_manage',
            'payment_methods_view_details',
            'seeder_view',
            'seeder_execution',
            'schedule_migration_admin',
            'platform_settings_view',
            'administrators_view',
        ],
        PlatformRole::SUPPORT => [
            'overview_view',
            'reconciliation_view',
            'audit_logs_view',
            'ecosystem_view',
            'plans_view',
            'subscriptions_view',
            'invoices_view',
            'platform_settings_view',
            'administrators_view',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Registered System Operations
    |--------------------------------------------------------------------------
    |
    | An explicitly approved, server-side registry of operations the Platform
    | Owner may authorise. API callers supply only the operation key; the
    | execution target is resolved here and can never be supplied by a client.
    | `environments` is an allowlist — production is deliberately absent from
    | every entry, so no registered operation can run in production.
    |
    */

    'system_operations' => [
        'reference_data' => [
            'name'        => 'Reference data',
            'description' => 'Seed shared reference records (currencies, countries, categories).',
            'purpose'     => 'Restore or refresh baseline reference records on a non-production environment.',
            'risk'        => 'low',
            'permission'  => 'system_operations_execute',
            'environments'=> ['local', 'testing'],
            'type'        => 'seeder',
            'target'      => 'Database\\Seeders\\ReferenceDataSeeder',
        ],
        'provider_types' => [
            'name'        => 'Provider types',
            'description' => 'Seed the provider type registry (salon, independent specialist, spa, …).',
            'purpose'     => 'Recreate the provider type registry after a schema change.',
            'risk'        => 'low',
            'permission'  => 'system_operations_execute',
            'environments'=> ['local', 'testing'],
            'type'        => 'seeder',
            'target'      => 'Database\\Seeders\\ProviderTypeSeeder',
        ],
        'business_categories' => [
            'name'        => 'Business categories',
            'description' => 'Seed the business category catalogue.',
            'purpose'     => 'Refresh the business category catalogue used by onboarding.',
            'risk'        => 'low',
            'permission'  => 'system_operations_execute',
            'environments'=> ['local', 'testing'],
            'type'        => 'seeder',
            'target'      => 'Database\\Seeders\\BusinessCategorySeeder',
        ],
        'service_templates' => [
            'name'        => 'Service templates',
            'description' => 'Seed the service template library.',
            'purpose'     => 'Restore the service template library on a development environment.',
            'risk'        => 'low',
            'permission'  => 'system_operations_execute',
            'environments'=> ['local', 'testing'],
            'type'        => 'seeder',
            'target'      => 'Database\\Seeders\\ServiceTemplateSeeder',
        ],
        'plan_catalogue' => [
            'name'        => 'Plan catalogue',
            'description' => 'Seed the commercial plan catalogue and its entitlements.',
            'purpose'     => 'Rebuild the commercial package catalogue on a non-production environment.',
            'risk'        => 'medium',
            'permission'  => 'system_operations_execute',
            'environments'=> ['local', 'testing'],
            'type'        => 'seeder',
            'target'      => 'Database\\Seeders\\PlanSeeder',
        ],
        'platform_products' => [
            'name'        => 'Platform products',
            'description' => 'Seed the platform product catalogue.',
            'purpose'     => 'Restore platform product records used by commercial invoicing.',
            'risk'        => 'medium',
            'permission'  => 'system_operations_execute',
            'environments'=> ['local', 'testing'],
            'type'        => 'seeder',
            'target'      => 'Database\\Seeders\\PlatformProductSeeder',
        ],
        'collection_accounts' => [
            'name'        => 'Collection accounts',
            'description' => 'Seed the platform collection (payment method) registry.',
            'purpose'     => 'Restore MTN MoMo / Airtel Money / bank collection account definitions.',
            'risk'        => 'medium',
            'permission'  => 'system_operations_execute',
            'environments'=> ['local', 'testing'],
            'type'        => 'seeder',
            'target'      => 'Database\\Seeders\\PlatformPaymentMethodSeeder',
        ],
        'application_status' => [
            'name'        => 'Application status report',
            'description' => 'Capture a read-only runtime status report (no data is written).',
            'purpose'     => 'Verify the application runtime is healthy before other operations.',
            'risk'        => 'low',
            'permission'  => 'system_operations_execute',
            'environments'=> ['local', 'testing'],
            'type'        => 'artisan',
            'target'      => 'about',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Platform Settings
    |--------------------------------------------------------------------------
    |
    | `editable` is the exhaustive allowlist of application settings that may
    | be changed from the workspace. Everything else is reported read-only,
    | operational status, or "requires server access" — never editable here.
    |
    */

    'settings' => [
        'editable' => [
            'workspace_notice' => [
                'label'       => 'Workspace notice',
                'type'        => 'string',
                'max'         => 300,
                'description' => 'Short notice shown at the top of the Platform Administration workspace.',
            ],
            'support_contact_email' => [
                'label'       => 'Support contact email',
                'type'        => 'email',
                'description' => 'Contact address surfaced to platform administrators.',
            ],
            'system_operations_enabled' => [
                'label'       => 'System operations enabled',
                'type'        => 'boolean',
                'description' => 'Master switch for the registered system operation registry in this environment.',
            ],
        ],

        // Names only. Values are never read or returned by the workspace.
        'server_access_required' => [
            'APP_KEY',
            'DB_PASSWORD',
            'FLUTTERWAVE_SECRET_KEY',
            'FLUTTERWAVE_PUBLIC_KEY',
            'SANCTUM_TOKEN_EXPIRATION',
            'PLATFORM_OWNERS',
            'PLATFORM_SUPER_ADMINS',
            'PLATFORM_DEVELOPERS',
            'PLATFORM_SUPPORT',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Environment Safeguards
    |--------------------------------------------------------------------------
    |
    | When set to true, database seeder execution through HTTP API endpoints
    | is strictly prohibited in production environments, regardless of role.
    |
    */

    'disable_seeders_in_production' => env('DISABLE_SEEDERS_IN_PRODUCTION', true),

];
