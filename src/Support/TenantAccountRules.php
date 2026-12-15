<?php

namespace Abdiaziizaweis\Accounting\Support;

use Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Abdiaziizaweis\Accounting\Models\AccountingAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;

/**
 * Tenant-aware account lookups and validation rules.
 */
final class TenantAccountRules
{
    /**
     * Apply organization / branch filters matching the current tenancy mode.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>|\Illuminate\Database\Query\Builder
     */
    public static function scopeQuery($query, ?AccountingContextInterface $context = null)
    {
        $context ??= app(AccountingContextInterface::class);

        if (TenancySchemaHelper::usesOrganizationId()) {
            $query->where('organization_id', $context->getOrganizationId());
        }

        if (TenancySchemaHelper::usesBranchId()) {
            $branchId = $context->getBranchId();
            if ($branchId !== null) {
                $query->where('branch_id', $branchId);
            }
        }

        return $query;
    }

    /**
     * Exists rule for accounting_accounts.id within the current context.
     */
    public static function exists(): Exists
    {
        $context = app(AccountingContextInterface::class);

        return Rule::exists('accounting_accounts', 'id')->where(function ($q) use ($context) {
            $q->whereNull('deleted_at');
            if (TenancySchemaHelper::usesOrganizationId()) {
                $q->where('organization_id', $context->getOrganizationId());
            }
            if (TenancySchemaHelper::usesBranchId()) {
                $branchId = $context->getBranchId();
                if ($branchId !== null) {
                    $q->where('branch_id', $branchId);
                }
            }
        });
    }

    public static function accountBelongsToContext(int $accountId): bool
    {
        $query = AccountingAccount::withoutGlobalScopes()
            ->whereKey($accountId)
            ->whereNull('deleted_at');

        self::scopeQuery($query);

        return $query->exists();
    }

    /**
     * @throws ValidationException
     */
    public static function assertAccountsInContext(int ...$accountIds): void
    {
        foreach ($accountIds as $accountId) {
            if (! self::accountBelongsToContext($accountId)) {
                throw ValidationException::withMessages([
                    'account_id' => ["Account {$accountId} was not found in the current accounting context."],
                ]);
            }
        }
    }

    /**
     * Exists rule for a host table id, scoped by organization_id when that column exists.
     */
    public static function hostExists(string $table, string $column = 'id'): Exists
    {
        $rule = Rule::exists($table, $column);
        $context = app(AccountingContextInterface::class);

        return $rule->where(function ($q) use ($table, $context) {
            if (\Illuminate\Support\Facades\Schema::hasColumn($table, 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            if (
                TenancySchemaHelper::usesOrganizationId()
                && \Illuminate\Support\Facades\Schema::hasColumn($table, 'organization_id')
            ) {
                $q->where('organization_id', $context->getOrganizationId());
            }
            if (
                TenancySchemaHelper::usesBranchId()
                && \Illuminate\Support\Facades\Schema::hasColumn($table, 'branch_id')
            ) {
                $branchId = $context->getBranchId();
                if ($branchId !== null) {
                    $q->where('branch_id', $branchId);
                }
            }
        });
    }

    /**
     * Stable cache/context segment for the current tenant (org + branch, or "single").
     */
    public static function contextCacheSegment(?AccountingContextInterface $context = null): string
    {
        $context ??= app(AccountingContextInterface::class);
        $parts = [];

        if (TenancySchemaHelper::usesOrganizationId()) {
            $parts[] = 'o'.(int) $context->getOrganizationId();
        }

        if (TenancySchemaHelper::usesBranchId()) {
            $parts[] = 'b'.(int) ($context->getBranchId() ?? 0);
        }

        return $parts === [] ? 'single' : implode('.', $parts);
    }
}
