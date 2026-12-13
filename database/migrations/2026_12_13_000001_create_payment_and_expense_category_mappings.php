<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;

/**
 * Maamuus-style payment-method and expense-category account maps.
 * Recreated after 2.1 dropped the legacy tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounting_payment_method_mappings')) {
            Schema::create('accounting_payment_method_mappings', function (Blueprint $table) {
                $table->id();
                TenancySchemaHelper::addOrganizationColumn($table);
                TenancySchemaHelper::addBranchColumn($table);
                $table->unsignedBigInteger('payment_method_id');
                $table->unsignedBigInteger('sales_debit_account_id');
                $table->unsignedBigInteger('sales_credit_account_id');
                $table->unsignedBigInteger('purchase_debit_account_id')->nullable();
                $table->unsignedBigInteger('purchase_credit_account_id')->nullable();
                $table->boolean('is_enabled')->default(true);
                $table->timestamps();

                $table->foreign('payment_method_id', 'acct_pm_map_pm_fk')
                    ->references('id')->on(TenancySchemaHelper::paymentMethodsTable())
                    ->cascadeOnDelete();
                $table->foreign('sales_debit_account_id', 'acct_pm_map_s_debit_fk')
                    ->references('id')->on('accounting_accounts')->restrictOnDelete();
                $table->foreign('sales_credit_account_id', 'acct_pm_map_s_credit_fk')
                    ->references('id')->on('accounting_accounts')->restrictOnDelete();
                $table->foreign('purchase_debit_account_id', 'acct_pm_map_p_debit_fk')
                    ->references('id')->on('accounting_accounts')->nullOnDelete();
                $table->foreign('purchase_credit_account_id', 'acct_pm_map_p_credit_fk')
                    ->references('id')->on('accounting_accounts')->nullOnDelete();

                TenancySchemaHelper::addOrgBranchIndex($table, 'acct_pm_map_org_branch_idx');

                if (TenancySchemaHelper::usesBranchId()) {
                    $table->unique(['branch_id', 'payment_method_id'], 'acct_pm_map_branch_pm_uq');
                } elseif (TenancySchemaHelper::usesOrganizationId()) {
                    $table->unique(['organization_id', 'payment_method_id'], 'acct_pm_map_org_pm_uq');
                } else {
                    $table->unique('payment_method_id', 'acct_pm_map_pm_uq');
                }
            });
        }

        if (! Schema::hasTable('accounting_expense_category_mappings')) {
            Schema::create('accounting_expense_category_mappings', function (Blueprint $table) {
                $table->id();
                TenancySchemaHelper::addOrganizationColumn($table);
                TenancySchemaHelper::addBranchColumn($table);
                $table->unsignedBigInteger('expense_category_id');
                $table->unsignedBigInteger('debit_account_id');
                $table->unsignedBigInteger('credit_account_id');
                $table->boolean('is_enabled')->default(true);
                $table->timestamps();

                $table->foreign('expense_category_id', 'acct_exp_map_cat_fk')
                    ->references('id')->on(TenancySchemaHelper::expenseCategoriesTable())
                    ->cascadeOnDelete();
                $table->foreign('debit_account_id', 'acct_exp_map_debit_fk')
                    ->references('id')->on('accounting_accounts')->restrictOnDelete();
                $table->foreign('credit_account_id', 'acct_exp_map_credit_fk')
                    ->references('id')->on('accounting_accounts')->restrictOnDelete();

                TenancySchemaHelper::addOrgBranchIndex($table, 'acct_exp_map_org_branch_idx');

                if (TenancySchemaHelper::usesBranchId()) {
                    $table->unique(['branch_id', 'expense_category_id'], 'acct_exp_map_branch_cat_uq');
                } elseif (TenancySchemaHelper::usesOrganizationId()) {
                    $table->unique(['organization_id', 'expense_category_id'], 'acct_exp_map_org_cat_uq');
                } else {
                    $table->unique('expense_category_id', 'acct_exp_map_cat_uq');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_expense_category_mappings');
        Schema::dropIfExists('accounting_payment_method_mappings');
    }
};
