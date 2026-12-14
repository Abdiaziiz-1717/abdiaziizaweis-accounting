<?php

namespace Abdiaziizaweis\Accounting\Tests;

use Abdiaziizaweis\Accounting\Models\AccountingAccount;
use Abdiaziizaweis\Accounting\Models\AccountingExpenseCategoryMapping;
use Abdiaziizaweis\Accounting\Models\AccountingPaymentMethodMapping;
use Abdiaziizaweis\Accounting\Models\AccountingTransaction;
use Abdiaziizaweis\Accounting\Services\AccountingDocumentBridge;
use Abdiaziizaweis\Accounting\Services\AccountingMappingSeeder;
use Abdiaziizaweis\Accounting\Services\AccountingMappingResolver;
use Abdiaziizaweis\Accounting\Services\OperationMappingService;
use Abdiaziizaweis\Accounting\Support\PaymentMethodOperationCatalog;
use Abdiaziizaweis\Accounting\Tests\Support\FakeDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentAndExpenseMappingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'accounting.operations' => [
                'sale.payment' => ['label' => 'Sale payment', 'sources' => ['amount']],
                'purchase.payment' => ['label' => 'Purchase payment', 'sources' => ['amount']],
                'expense.recorded' => ['label' => 'Expense', 'sources' => ['amount']],
                'hotel.payment' => ['label' => 'Hotel payment', 'sources' => ['amount']],
            ],
            'accounting.payment_method_operations' => [
                'sale.payment',
                'purchase.payment',
                'hotel.payment',
            ],
        ]);
    }

    public function test_payment_method_mapping_posts_for_operation_key(): void
    {
        app(AccountingMappingSeeder::class)->seedDefaultsForBranch(0, 0);

        $cashId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'cash_and_cash_equivalents')->value('id');
        $arId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'accounts_receivable')->value('id');

        $pmId = (int) DB::table('payment_methods')->insertGetId([
            'name' => 'Cash',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AccountingPaymentMethodMapping::query()->create([
            'payment_method_id' => $pmId,
            'operation_key' => 'sale.payment',
            'debit_account_id' => $cashId,
            'credit_account_id' => $arId,
            'is_enabled' => true,
        ]);

        app(AccountingDocumentBridge::class)->record(new FakeDocument('sale.payment', [
            'amount' => 50,
            'payment_method_id' => $pmId,
        ], 11));

        $tx = AccountingTransaction::withoutGlobalScopes()->where('transactionable_id', 11)->first();
        $this->assertSame('mapped', $tx->status->value);
        $this->assertTrue($tx->journalEntry->lines->contains(fn ($l) => (int) $l->account_id === $cashId && (float) $l->debit === 50.0));
    }

    public function test_same_payment_method_can_map_different_operations(): void
    {
        app(AccountingMappingSeeder::class)->seedDefaultsForBranch(0, 0);

        $cashId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'cash_and_cash_equivalents')->value('id');
        $bankId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'bank')->value('id');
        $arId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'accounts_receivable')->value('id');

        $pmId = (int) DB::table('payment_methods')->insertGetId([
            'name' => 'Card',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AccountingPaymentMethodMapping::query()->create([
            'payment_method_id' => $pmId,
            'operation_key' => 'sale.payment',
            'debit_account_id' => $cashId,
            'credit_account_id' => $arId,
            'is_enabled' => true,
        ]);
        AccountingPaymentMethodMapping::query()->create([
            'payment_method_id' => $pmId,
            'operation_key' => 'hotel.payment',
            'debit_account_id' => $bankId,
            'credit_account_id' => $arId,
            'is_enabled' => true,
        ]);

        $sale = app(AccountingMappingResolver::class)->resolvePaymentMethod($pmId, 'sale.payment');
        $hotel = app(AccountingMappingResolver::class)->resolvePaymentMethod($pmId, 'hotel.payment');

        $this->assertSame($cashId, $sale['debit_account_id']);
        $this->assertSame($bankId, $hotel['debit_account_id']);
    }

    public function test_catalog_rejects_unknown_payment_method_operation(): void
    {
        $this->expectException(ValidationException::class);
        PaymentMethodOperationCatalog::assertAllowed('refund.payment');
    }

    public function test_catalog_rejects_payment_op_missing_from_operations_catalog(): void
    {
        config([
            'accounting.payment_method_operations' => ['ghost.payment'],
        ]);

        $this->expectException(ValidationException::class);
        PaymentMethodOperationCatalog::assertAllowed('ghost.payment');
    }

    public function test_expense_category_mapping_posts_expense(): void
    {
        app(AccountingMappingSeeder::class)->seedDefaultsForBranch(0, 0);

        $expenseId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'office_expenses')->value('id');
        $cashId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'cash_and_cash_equivalents')->value('id');

        $catId = (int) DB::table('expense_categories')->insertGetId([
            'name' => 'Office',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AccountingExpenseCategoryMapping::query()->create([
            'expense_category_id' => $catId,
            'debit_account_id' => $expenseId,
            'credit_account_id' => $cashId,
            'is_enabled' => true,
        ]);

        app(AccountingDocumentBridge::class)->record(new FakeDocument('expense.recorded', [
            'amount' => 25,
            'expense_category_id' => $catId,
        ], 12));

        $tx = AccountingTransaction::withoutGlobalScopes()->where('transactionable_id', 12)->first();
        $this->assertSame('mapped', $tx->status->value);
        $this->assertEquals(25.0, (float) $tx->journalEntry->lines->sum('debit'));
    }

    public function test_operation_mapping_still_works_without_payment_method_id(): void
    {
        app(AccountingMappingSeeder::class)->seedDefaultsForBranch(0, 0);

        app(OperationMappingService::class)->replace('sale.payment', [
            ['account_key' => 'cash_and_cash_equivalents', 'side' => 'debit', 'amount_source' => 'amount'],
            ['account_key' => 'accounts_receivable', 'side' => 'credit', 'amount_source' => 'amount'],
        ], 'Sale payment', true);

        app(AccountingDocumentBridge::class)->record(new FakeDocument('sale.payment', [
            'amount' => 10,
        ], 13));

        $tx = AccountingTransaction::withoutGlobalScopes()->where('transactionable_id', 13)->first();
        $this->assertSame('mapped', $tx->status->value);
    }
}
