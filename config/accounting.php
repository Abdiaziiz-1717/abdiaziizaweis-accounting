<?php

use Abdiaziizaweis\Accounting\Auth\DefaultAccountingAuth;
use Abdiaziizaweis\Accounting\Http\Middleware\ResolveAccountingContext;

return [
    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | single_tenant | multi_tenant | multi_branch | multi_tenant_multi_branch
    |
    | Start with single_tenant for simple apps.
    | Change to multi_branch or multi_tenant_multi_branch only when you need
    | multiple organizations or branches.
    */
    'tenancy_mode' => 'single_tenant',

    /*
    | When true, a super-admin user with no organization_id may access any branch.
    | Default false — org-less super-admins are denied branch access.
    */
    'allow_global_super_admin' => false,

    'currency' => 'USD',

    /* First month of fiscal year (1–12). */
    'fy_start' => 1,

    'route_prefix' => 'api/v1/accounting',

    /*
    | Set to whatever auth middleware your app uses.
    | Examples:
    | 'auth' — Laravel session auth (default)
    | 'auth:sanctum' — Laravel Sanctum
    | 'auth:api' — Laravel Passport
    | 'auth:jwt' — JWT auth
    | Any custom middleware your app registers
    */
    'middleware' => [
        'auth',
        ResolveAccountingContext::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Optional permission gates on destructive routes
    |--------------------------------------------------------------------------
    |
    | When enabled=true, write/destructive routes require the mapped Gate/ability
    | via the `accounting.permission` middleware. Read routes stay auth-only.
    | Default remains off so small apps keep working with login alone.
    */
    'permissions' => [
        'enabled' => false,
        'map' => [
            'bootstrap' => 'accounting.bootstrap',
            'settings.write' => 'accounting.settings',
            'settings.close' => 'accounting.close_books',
            'accounts.write' => 'accounting.accounts',
            'journals.write' => 'accounting.journals',
            'transactions.map' => 'accounting.map',
            'transactions.unmap' => 'accounting.unmap',
            'operations.write' => 'accounting.operations',
            'payment_method_mappings.write' => 'accounting.mappings',
            'expense_category_mappings.write' => 'accounting.mappings',
            'transfers.write' => 'accounting.transfers',
            'fixed_assets.write' => 'accounting.fixed_assets',
        ],
    ],

    'auth' => [
        'guard' => DefaultAccountingAuth::class,
    ],

    'audit' => [
        'driver' => \Abdiaziizaweis\Accounting\Audit\NullAccountingAudit::class,
        // Options:
        // NullAccountingAudit::class — no dedicated audit store (default)
        // SpatieAccountingAudit::class — log via Spatie activitylog
        // Or provide your own class implementing AccountingAuditInterface
        //
        // When using NullAccountingAudit, high-risk events (void/unmap/map/close)
        // are still written to the Laravel log unless this is false.
        'log_high_risk_when_null' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Host model class map (MAAMUUS-style defaults)
    |--------------------------------------------------------------------------
    */
    'models' => [
        'user' => \App\Models\User::class,
        'organization' => \App\Models\Organization::class,
        'branch' => \App\Models\Branch::class,
        'payment_method' => \App\Models\PaymentMethod::class,
        'expense_category' => \App\Models\ExpenseCategory::class,
    ],

    'tables' => [
        'organizations' => 'organizations',
        'branches' => 'branches',
        'users' => 'users',
        'payment_methods' => 'payment_methods',
        'expense_categories' => 'expense_categories',
    ],

    /*
    |--------------------------------------------------------------------------
    | Operation catalog (optional host contract)
    |--------------------------------------------------------------------------
    |
    | Empty = any operation_key / amount_source is allowed (default).
    | When filled, PUT/replace only accepts listed keys and their sources.
    | Set require_operation_catalog=true in production to reject an empty catalog.
    |
    | Example:
    | 'sale.recorded' => [
    |     'label' => 'Sale recorded',
    |     'sources' => ['amount', 'cost'],
    | ],
    */
    'operations' => [],

    /*
    | When true, an empty `operations` catalog is treated as enforced (nothing
    | allowed until the host fills it). Recommended for production hosts.
    */
    'require_operation_catalog' => false,

    /*
    |--------------------------------------------------------------------------
    | Payment-method operations (host contract)
    |--------------------------------------------------------------------------
    |
    | Which operation keys use payment-method account maps.
    | Each key must also exist in `operations` when that catalog is filled.
    |
    | Example:
    | ['sale.payment', 'purchase.payment']
    | or
    | 'sale.payment' => ['label' => 'Sale payment'],
    */
    'payment_method_operations' => [],
];
