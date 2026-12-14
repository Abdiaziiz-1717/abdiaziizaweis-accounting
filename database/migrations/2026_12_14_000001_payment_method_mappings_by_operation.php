<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;

/**
 * Payment method maps become per (payment_method, operation_key) debit/credit pairs.
 * Host declares allowed operation keys in config(accounting.payment_method_operations).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounting_payment_method_mappings')) {
            $this->createFreshTable();

            return;
        }

        if (Schema::hasColumn('accounting_payment_method_mappings', 'operation_key')) {
            return;
        }

        Schema::create('accounting_payment_method_mappings_new', function (Blueprint $table) {
            $this->defineTable($table);
        });

        $rows = DB::table('accounting_payment_method_mappings')->orderBy('id')->get();
        foreach ($rows as $row) {
            $base = [
                'payment_method_id' => $row->payment_method_id,
                'is_enabled' => (bool) ($row->is_enabled ?? true),
                'created_at' => $row->created_at ?? now(),
                'updated_at' => $row->updated_at ?? now(),
            ];
            if (TenancySchemaHelper::usesOrganizationId() && isset($row->organization_id)) {
                $base['organization_id'] = $row->organization_id;
            }
            if (TenancySchemaHelper::usesBranchId() && isset($row->branch_id)) {
                $base['branch_id'] = $row->branch_id;
            }

            if (! empty($row->sales_debit_account_id) && ! empty($row->sales_credit_account_id)) {
                DB::table('accounting_payment_method_mappings_new')->insert($base + [
                    'operation_key' => 'sale.payment',
                    'debit_account_id' => $row->sales_debit_account_id,
                    'credit_account_id' => $row->sales_credit_account_id,
                ]);
            }

            if (! empty($row->purchase_debit_account_id) && ! empty($row->purchase_credit_account_id)) {
                DB::table('accounting_payment_method_mappings_new')->insert($base + [
                    'operation_key' => 'purchase.payment',
                    'debit_account_id' => $row->purchase_debit_account_id,
                    'credit_account_id' => $row->purchase_credit_account_id,
                ]);
            }
        }

        Schema::drop('accounting_payment_method_mappings');
        Schema::rename('accounting_payment_method_mappings_new', 'accounting_payment_method_mappings');
    }

    public function down(): void
    {
        // Irreversible shape change; keep table as-is.
    }

    protected function createFreshTable(): void
    {
        Schema::create('accounting_payment_method_mappings', function (Blueprint $table) {
            $this->defineTable($table);
        });
    }

    protected function defineTable(Blueprint $table): void
    {
        $table->id();
        TenancySchemaHelper::addOrganizationColumn($table);
        TenancySchemaHelper::addBranchColumn($table);
        $table->unsignedBigInteger('payment_method_id');
        $table->string('operation_key', 120);
        $table->unsignedBigInteger('debit_account_id');
        $table->unsignedBigInteger('credit_account_id');
        $table->boolean('is_enabled')->default(true);
        $table->timestamps();

        $table->foreign('payment_method_id', 'acct_pm_op_pm_fk')
            ->references('id')->on(TenancySchemaHelper::paymentMethodsTable())
            ->cascadeOnDelete();
        $table->foreign('debit_account_id', 'acct_pm_op_debit_fk')
            ->references('id')->on('accounting_accounts')->restrictOnDelete();
        $table->foreign('credit_account_id', 'acct_pm_op_credit_fk')
            ->references('id')->on('accounting_accounts')->restrictOnDelete();

        TenancySchemaHelper::addOrgBranchIndex($table, 'acct_pm_op_org_branch_idx');

        if (TenancySchemaHelper::usesBranchId()) {
            $table->unique(['branch_id', 'payment_method_id', 'operation_key'], 'acct_pm_op_branch_pm_op_uq');
        } elseif (TenancySchemaHelper::usesOrganizationId()) {
            $table->unique(['organization_id', 'payment_method_id', 'operation_key'], 'acct_pm_op_org_pm_op_uq');
        } else {
            $table->unique(['payment_method_id', 'operation_key'], 'acct_pm_op_pm_op_uq');
        }
    }
};
