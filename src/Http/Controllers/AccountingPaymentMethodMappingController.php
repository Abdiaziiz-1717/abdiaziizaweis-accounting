<?php

namespace Abdiaziizaweis\Accounting\Http\Controllers;

use Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Abdiaziizaweis\Accounting\Http\Traits\ApiResponseTrait;
use Abdiaziizaweis\Accounting\Models\AccountingPaymentMethodMapping;
use Abdiaziizaweis\Accounting\Services\AccountingMappingResolver;
use Abdiaziizaweis\Accounting\Support\PaymentMethodOperationCatalog;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
                'debitAccount:id,name,number,key_name',
                'creditAccount:id,name,number,key_name',
            ])
            ->orderBy('payment_method_id')
            ->orderBy('operation_key')
            ->get();

        return $this->successResponse([
            'allowed_operations' => collect(PaymentMethodOperationCatalog::keys())->map(fn (string $key) => [
                'operation_key' => $key,
                'label' => PaymentMethodOperationCatalog::label($key),
            ])->values(),
            'mappings' => $rows,
        ]);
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

        $allowedOps = PaymentMethodOperationCatalog::keys();
        if ($allowedOps === []) {
            throw ValidationException::withMessages([
                'mappings' => ['Configure config(accounting.payment_method_operations) before saving payment method maps.'],
            ]);
        }

        $validated = $request->validate([
            'mappings' => ['required', 'array', 'min:1'],
            'mappings.*.payment_method_id' => ['required', 'integer', $pmRule],
            'mappings.*.operation_key' => ['required', 'string', 'max:120', Rule::in($allowedOps)],
            'mappings.*.debit_account_id' => ['required', 'integer', $accountRule],
            'mappings.*.credit_account_id' => ['required', 'integer', $accountRule],
            'mappings.*.is_enabled' => ['sometimes', 'boolean'],
        ]);

        foreach ($validated['mappings'] as $index => $row) {
            try {
                PaymentMethodOperationCatalog::assertAllowed($row['operation_key']);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages([
                    "mappings.{$index}.operation_key" => $e->errors()['operation_key'] ?? ['Invalid operation key.'],
                ]);
            }
        }

        $rows = DB::transaction(function () use ($validated, $orgId, $branchId) {
            $saved = [];
            foreach ($validated['mappings'] as $row) {
                $match = [
                    'payment_method_id' => $row['payment_method_id'],
                    'operation_key' => $row['operation_key'],
                ];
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
            AccountingPaymentMethodMapping::query()
                ->with([
                    'paymentMethod',
                    'debitAccount:id,name,number,key_name',
                    'creditAccount:id,name,number,key_name',
                ])
                ->whereIn('id', collect($rows)->pluck('id'))
                ->get(),
            'Payment method mappings saved'
        );
    }
}
