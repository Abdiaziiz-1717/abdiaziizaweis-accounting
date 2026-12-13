<?php

namespace Abdiaziizaweis\Accounting\Tests;

use Abdiaziizaweis\Accounting\Models\AccountingAccount;
use Abdiaziizaweis\Accounting\Models\AccountingExpenseCategoryMapping;
use Abdiaziizaweis\Accounting\Models\AccountingPaymentMethodMapping;
use Abdiaziizaweis\Accounting\Models\AccountingTransaction;
use Abdiaziizaweis\Accounting\Services\AccountingDocumentBridge;
use Abdiaziizaweis\Accounting\Services\AccountingMappingSeeder;
use Abdiaziizaweis\Accounting\Services\AccountingMappingResolver;
use Abdiaziizaweis\Accounting\Tests\Support\FakeDocument;
use Illuminate\Support\Facades\DB;

class PaymentAndExpenseMappingTest extends TestCase
{
    public function test_payment_method_mapping_posts_sale_payment(): void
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
            'sales_debit_account_id' => $cashId,
            'sales_credit_account_id' => $arId,
            'is_enabled' => true,
        ]);

        app(AccountingDocumentBridge::class)->record(new FakeDocument('sale.payment', [
            'amount' => 50,
            'payment_method_id' => $pmId,
        ], 11));

        $tx = AccountingTransaction::withoutGlobalScopes()->where('transactionable_id', 11)->first();
        $this->assertSame('mapped', $tx->status->value);
        $this->assertEquals(50.0, (float) $tx->journalEntry->lines->sum('debit'));
        $this->assertTrue($tx->journalEntry->lines->contains(fn ($l) => (int) $l->account_id === $cashId && (float) $l->debit === 50.0));
        $this->assertTrue($tx->journalEntry->lines->contains(fn ($l) => (int) $l->account_id === $arId && (float) $l->credit === 50.0));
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

    public function test_resolver_prefers_expense_category_over_payment_method(): void
    {
        app(AccountingMappingSeeder::class)->seedDefaultsForBranch(0, 0);

        $expenseId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'office_expenses')->value('id');
        $cashId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'cash_and_cash_equivalents')->value('id');
        $arId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'accounts_receivable')->value('id');

        $pmId = (int) DB::table('payment_methods')->insertGetId([
            'name' => 'Card',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $catId = (int) DB::table('expense_categories')->insertGetId([
            'name' => 'Travel',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AccountingPaymentMethodMapping::query()->create([
            'payment_method_id' => $pmId,
            'sales_debit_account_id' => $cashId,
            'sales_credit_account_id' => $arId,
            'is_enabled' => true,
        ]);
        AccountingExpenseCategoryMapping::query()->create([
            'expense_category_id' => $catId,
            'debit_account_id' => $expenseId,
            'credit_account_id' => $cashId,
            'is_enabled' => true,
        ]);

        $resolved = app(AccountingMappingResolver::class)->resolve($pmId, $catId, 'sales');
        $this->assertSame($expenseId, $resolved['debit_account_id']);
        $this->assertSame($cashId, $resolved['credit_account_id']);
    }
}
