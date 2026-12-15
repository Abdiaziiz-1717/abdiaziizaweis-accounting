<?php

namespace Abdiaziizaweis\Accounting\Tests;

use Abdiaziizaweis\Accounting\Models\AccountingAccount;
use Abdiaziizaweis\Accounting\Models\AccountingTransaction;
use Abdiaziizaweis\Accounting\Services\AccountingMappingResolver;
use Abdiaziizaweis\Accounting\Services\AccountingMappingSeeder;
use Abdiaziizaweis\Accounting\Services\AccountingTransactionService;
use Abdiaziizaweis\Accounting\Services\OperationMappingService;
use Abdiaziizaweis\Accounting\Support\OperationCatalog;
use Abdiaziizaweis\Accounting\Support\TenantAccountRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class SecurityHardeningTest extends TestCase
{
    public function test_map_with_accounts_rejects_unknown_account_ids(): void
    {
        app(AccountingMappingSeeder::class)->seedDefaultsForBranch(0, 0);

        $accountId = AccountingAccount::withoutGlobalScopes()->where('key_name', 'undeposited_funds')->value('id');
        $this->assertNotNull($accountId);

        $tx = AccountingTransaction::withoutGlobalScopes()->create([
            'type' => 'sale.payment',
            'amount' => 50,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'transaction_date' => now()->toDateString(),
            'status' => 'not_mapped',
        ]);

        $this->expectException(ValidationException::class);

        app(AccountingTransactionService::class)->mapWithAccounts($tx, (int) $accountId, 999999);
    }

    public function test_resolve_account_id_rejects_foreign_id(): void
    {
        app(AccountingMappingSeeder::class)->seedDefaultsForBranch(0, 0);

        $this->assertNull(
            app(\Abdiaziizaweis\Accounting\Services\OperationMappingCompiler::class)
                ->resolveAccountId(999999, null)
        );

        $accountId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'undeposited_funds')->value('id');
        $this->assertTrue(TenantAccountRules::accountBelongsToContext($accountId));
        $this->assertSame(
            $accountId,
            app(\Abdiaziizaweis\Accounting\Services\OperationMappingCompiler::class)
                ->resolveAccountId($accountId, null)
        );
    }

    public function test_mapping_cache_keys_include_context_segment(): void
    {
        Cache::flush();

        $resolver = app(AccountingMappingResolver::class);
        $this->assertSame('single', TenantAccountRules::contextCacheSegment());

        // Forget bumps a version keyed by context segment; should not throw.
        $resolver->forget(null);
        $this->assertTrue(Cache::has('acct.mapping.v.single'));
    }

    public function test_require_operation_catalog_enforces_empty_catalog(): void
    {
        config(['accounting.operations' => []]);
        config(['accounting.require_operation_catalog' => false]);
        $this->assertFalse(OperationCatalog::isEnforced());

        config(['accounting.require_operation_catalog' => true]);
        $this->assertTrue(OperationCatalog::isEnforced());

        $this->expectException(ValidationException::class);
        app(OperationMappingService::class)->replace('sale.recorded', [
            ['account_key' => 'cash', 'side' => 'debit', 'amount_source' => 'amount'],
            ['account_key' => 'sales_revenue', 'side' => 'credit', 'amount_source' => 'amount'],
        ]);
    }

    public function test_filter_allowlist_ignores_unknown_fields(): void
    {
        $controller = new class extends \Abdiaziizaweis\Accounting\Http\Controllers\BaseController
        {
            protected $model = AccountingTransaction::class;

            protected $searchableFields = ['type'];

            protected $sortableFields = ['id'];

            protected $filterableFields = ['type', 'status'];

            public function probe($request)
            {
                $query = AccountingTransaction::query();

                return $this->applyApiFilters(
                    $query,
                    $request,
                    $this->searchableFields,
                    $this->sortableFields,
                    'id',
                    'desc',
                    $this->filterableFields
                );
            }
        };

        AccountingTransaction::withoutGlobalScopes()->create([
            'type' => 'sale.recorded',
            'amount' => 10,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'transaction_date' => now()->toDateString(),
            'status' => 'not_mapped',
        ]);

        $request = \Illuminate\Http\Request::create('/x', 'GET', [
            'filter' => [
                'type' => 'sale.recorded',
                'owner_user_id' => 1, // not allowlisted
            ],
        ]);

        $sql = $controller->probe($request)->toSql();
        $this->assertStringContainsString('type', $sql);
        $this->assertStringNotContainsString('owner_user_id', $sql);
    }
}
