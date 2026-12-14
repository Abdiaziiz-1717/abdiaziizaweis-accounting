<?php

namespace Abdiaziizaweis\Accounting\Services;

use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Abdiaziizaweis\Accounting\Models\AccountingExpenseCategoryMapping;
use Abdiaziizaweis\Accounting\Models\AccountingPaymentMethodMapping;
use Abdiaziizaweis\Accounting\Support\PaymentMethodOperationCatalog;
use Illuminate\Support\Facades\Cache;

/**
 * Resolve payment-method (per operation key) and expense-category account pairs.
 */
class AccountingMappingResolver
{
    public const CACHE_TTL_SECONDS = 300;

    public function forget(?int $branchId = null): void
    {
        $key = $this->versionKey($branchId);
        Cache::forever($key, $this->version($branchId) + 1);
    }

    /**
     * @return array{debit_account_id: int, credit_account_id: int}|null
     */
    public function resolvePaymentMethod(int $paymentMethodId, string $operationKey): ?array
    {
        if (! PaymentMethodOperationCatalog::has($operationKey)) {
            return null;
        }

        $cacheKey = $this->entryKey('pm', (string) $paymentMethodId, $operationKey);

        $payload = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($paymentMethodId, $operationKey) {
            $mapping = AccountingPaymentMethodMapping::query()
                ->where('payment_method_id', $paymentMethodId)
                ->where('operation_key', $operationKey)
                ->where('is_enabled', true)
                ->first();

            if (! $mapping) {
                return null;
            }

            return [
                'debit_account_id' => (int) $mapping->debit_account_id,
                'credit_account_id' => (int) $mapping->credit_account_id,
            ];
        });

        return is_array($payload) ? $payload : null;
    }

    /**
     * @return array{debit_account_id: int, credit_account_id: int}|null
     */
    public function resolveExpenseCategory(int $expenseCategoryId): ?array
    {
        $cacheKey = $this->entryKey('exp', (string) $expenseCategoryId, '-');

        $payload = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($expenseCategoryId) {
            $mapping = AccountingExpenseCategoryMapping::query()
                ->where('expense_category_id', $expenseCategoryId)
                ->where('is_enabled', true)
                ->first();

            if (! $mapping) {
                return null;
            }

            return [
                'debit_account_id' => (int) $mapping->debit_account_id,
                'credit_account_id' => (int) $mapping->credit_account_id,
            ];
        });

        return is_array($payload) ? $payload : null;
    }

    /**
     * Priority: expense category → payment method for the transaction operation key.
     *
     * @return array{debit_account_id: int, credit_account_id: int}|null
     */
    public function resolve(?int $paymentMethodId, ?int $expenseCategoryId, ?string $operationKey = null): ?array
    {
        if ($expenseCategoryId) {
            $result = $this->resolveExpenseCategory($expenseCategoryId);
            if ($result) {
                return $result;
            }
        }

        if ($paymentMethodId && $operationKey) {
            $result = $this->resolvePaymentMethod($paymentMethodId, $operationKey);
            if ($result) {
                return $result;
            }
        }

        return null;
    }

    protected function versionKey(?int $branchId): string
    {
        if (TenancySchemaHelper::usesBranchId() && $branchId) {
            return "acct.mapping.v.{$branchId}";
        }

        return 'acct.mapping.v.global';
    }

    protected function version(?int $branchId = null): int
    {
        return (int) Cache::get($this->versionKey($branchId), 1);
    }

    protected function entryKey(string $kind, string $a, string $b): string
    {
        $branchId = TenancySchemaHelper::usesBranchId()
            ? (int) (app(\Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface::class)->getBranchId() ?? 0)
            : 0;
        $ver = $this->version($branchId > 0 ? $branchId : null);

        return "acct.map.{$ver}.{$branchId}.{$kind}.{$a}.{$b}";
    }
}
