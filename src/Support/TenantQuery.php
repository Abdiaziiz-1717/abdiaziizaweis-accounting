<?php

namespace Abdiaziizaweis\Accounting\Support;

use Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Illuminate\Database\Eloquent\Builder;

/**
 * Apply current accounting context filters without relying on global scopes.
 */
final class TenantQuery
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, ?AccountingContextInterface $context = null): Builder
    {
        if (TenancySchemaHelper::isSingleTenant()) {
            return $query;
        }

        $context ??= app(AccountingContextInterface::class);
        $table = $query->getModel()->getTable();

        if (TenancySchemaHelper::usesOrganizationId()) {
            $query->where("{$table}.organization_id", $context->getOrganizationId());
        }

        if (TenancySchemaHelper::usesBranchId()) {
            $branchId = $context->getBranchId();
            if ($branchId !== null) {
                $query->where("{$table}.branch_id", $branchId);
            }
        }

        return $query;
    }
}
