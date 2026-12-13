<?php

namespace Abdiaziizaweis\Accounting\Http\Controllers;

use Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Abdiaziizaweis\Accounting\Http\Traits\ApiResponseTrait;
use Abdiaziizaweis\Accounting\Models\AccountingExpenseCategoryMapping;
use Abdiaziizaweis\Accounting\Services\AccountingMappingResolver;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class AccountingExpenseCategoryMappingController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected AccountingMappingResolver $resolver,
    ) {}

    public function index()
    {
        $rows = AccountingExpenseCategoryMapping::query()
            ->with([
                'expenseCategory',
                'debitAccount:id,name,number,key_name',
                'creditAccount:id,name,number,key_name',
            ])
            ->orderBy('expense_category_id')
            ->get();

        return $this->successResponse($rows);
    }

    public function upsert(Request $request)
    {
        $context = app(AccountingContextInterface::class);
        $orgId = $context->getOrganizationId();
        $branchId = $context->getBranchId();

        $accountRule = Rule::exists('accounting_accounts', 'id')->where(function ($q) use ($orgId) {
            $q->whereNull('deleted_at');
            if (TenancySchemaHelper::usesOrganizationId()) {
                $q->where('organization_id', $orgId);
            }
        });

        $catTable = TenancySchemaHelper::expenseCategoriesTable();
        $catRule = Rule::exists($catTable, 'id');
        if (Schema::hasColumn($catTable, 'deleted_at')) {
            $catRule = Rule::exists($catTable, 'id')->whereNull('deleted_at');
        }

        $validated = $request->validate([
            'mappings' => ['required', 'array', 'min:1'],
            'mappings.*.expense_category_id' => ['required', 'integer', $catRule],
            'mappings.*.debit_account_id' => ['required', 'integer', $accountRule],
            'mappings.*.credit_account_id' => ['required', 'integer', $accountRule],
            'mappings.*.is_enabled' => ['sometimes', 'boolean'],
        ]);

        $rows = DB::transaction(function () use ($validated, $orgId, $branchId) {
            $saved = [];
            foreach ($validated['mappings'] as $row) {
                $match = ['expense_category_id' => $row['expense_category_id']];
                if (TenancySchemaHelper::usesBranchId()) {
                    $match['branch_id'] = $branchId;
                } elseif (TenancySchemaHelper::usesOrganizationId()) {
                    $match['organization_id'] = $orgId;
                }

                $saved[] = AccountingExpenseCategoryMapping::query()->updateOrCreate(
                    $match,
                    TenancySchemaHelper::filterTenantAttributes([
                        'organization_id' => $orgId,
                        'branch_id' => $branchId,
                        'debit_account_id' => $row['debit_account_id'],
                        'credit_account_id' => $row['credit_account_id'],
                        'is_enabled' => $row['is_enabled'] ?? true,
                    ])
                );
            }

            return $saved;
        });

        $this->resolver->forget($branchId);

        return $this->successResponse(
            AccountingExpenseCategoryMapping::query()
                ->with([
                    'expenseCategory',
                    'debitAccount:id,name,number,key_name',
                    'creditAccount:id,name,number,key_name',
                ])
                ->whereIn('id', collect($rows)->pluck('id'))
                ->get(),
            'Expense category mappings saved'
        );
    }
}
