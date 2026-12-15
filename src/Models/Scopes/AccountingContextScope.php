<?php

namespace Abdiaziizaweis\Accounting\Models\Scopes;

use Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class AccountingContextScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (TenancySchemaHelper::isSingleTenant()) {
            return;
        }

        $context = app(AccountingContextInterface::class);
        $table = $model->getTable();

        // Align with TenancySchemaHelper columns for the active mode:
        // multi_tenant → organization_id only
        // multi_branch → branch_id only
        // multi_tenant_multi_branch → both
        if (TenancySchemaHelper::usesOrganizationId()) {
            $builder->where("{$table}.organization_id", $context->getOrganizationId());
        }

        if (TenancySchemaHelper::usesBranchId()) {
            $branchId = $context->getBranchId();
            if ($branchId !== null) {
                $builder->where("{$table}.branch_id", $branchId);
            }
        }
    }
}
