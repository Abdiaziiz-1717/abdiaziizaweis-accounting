<?php

namespace Abdiaziizaweis\Accounting\Http\Controllers;

use Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Abdiaziizaweis\Accounting\Http\Traits\ApiResponseTrait;
use Abdiaziizaweis\Accounting\Models\AccountingPaymentMethodMapping;
use Abdiaziizaweis\Accounting\Services\AccountingMappingResolver;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class AccountingPaymentMethodMappingController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected AccountingMappingResolver $resolver,
    ) {}

    public function index()
    {
        $rows = AccountingPaymentMethodMapping::query()
            ->with([
                'paymentMethod',
                'salesDebitAccount:id,name,number,key_name',
                'salesCreditAccount:id,name,number,key_name',
                'purchaseDebitAccount:id,name,number,key_name',
                'purchaseCreditAccount:id,name,number,key_name',
            ])
            ->orderBy('payment_method_id')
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

        $pmTable = TenancySchemaHelper::paymentMethodsTable();
        $pmRule = Rule::exists($pmTable, 'id');
        if (Schema::hasColumn($pmTable, 'deleted_at')) {
            $pmRule = Rule::exists($pmTable, 'id')->whereNull('deleted_at');
        }

        $validated = $request->validate([
            'mappings' => ['required', 'array', 'min:1'],
            'mappings.*.payment_method_id' => ['required', 'integer', $pmRule],
            'mappings.*.sales_debit_account_id' => ['required', 'integer', $accountRule],
            'mappings.*.sales_credit_account_id' => ['required', 'integer', $accountRule],
            'mappings.*.purchase_debit_account_id' => [
                'nullable', 'integer', 'required_with:mappings.*.purchase_credit_account_id', $accountRule,
            ],
            'mappings.*.purchase_credit_account_id' => [
                'nullable', 'integer', 'required_with:mappings.*.purchase_debit_account_id', $accountRule,
            ],
            'mappings.*.is_enabled' => ['sometimes', 'boolean'],
        ]);

        $rows = DB::transaction(function () use ($validated, $orgId, $branchId) {
            $saved = [];
            foreach ($validated['mappings'] as $row) {
                $match = ['payment_method_id' => $row['payment_method_id']];
                if (TenancySchemaHelper::usesBranchId()) {
                    $match['branch_id'] = $branchId;
                } elseif (TenancySchemaHelper::usesOrganizationId()) {
                    $match['organization_id'] = $orgId;
                }

                $saved[] = AccountingPaymentMethodMapping::query()->updateOrCreate(
                    $match,
                    TenancySchemaHelper::filterTenantAttributes([
                        'organization_id' => $orgId,
                        'branch_id' => $branchId,
                        'sales_debit_account_id' => $row['sales_debit_account_id'],
                        'sales_credit_account_id' => $row['sales_credit_account_id'],
                        'purchase_debit_account_id' => $row['purchase_debit_account_id'] ?? null,
                        'purchase_credit_account_id' => $row['purchase_credit_account_id'] ?? null,
                        'is_enabled' => $row['is_enabled'] ?? true,
                    ])
                );
            }

            return $saved;
        });

        $this->resolver->forget($branchId);

        return $this->successResponse(
            AccountingPaymentMethodMapping::query()
                ->with([
                    'paymentMethod',
                    'salesDebitAccount:id,name,number,key_name',
                    'salesCreditAccount:id,name,number,key_name',
                    'purchaseDebitAccount:id,name,number,key_name',
                    'purchaseCreditAccount:id,name,number,key_name',
                ])
                ->whereIn('id', collect($rows)->pluck('id'))
                ->get(),
            'Payment method mappings saved'
        );
    }
}
