<?php

use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_fixed_assets', function (Blueprint $table) {
            $table->id();
            TenancySchemaHelper::addOrganizationColumn($table);
            TenancySchemaHelper::addBranchColumn($table);
            $table->foreignId('owner_user_id')->nullable()->constrained(TenancySchemaHelper::usersTable())->nullOnDelete();

            $table->string('name');
            $table->string('code', 80)->nullable();
            $table->text('notes')->nullable();

            $table->decimal('cost', 15, 2);
            $table->decimal('salvage_value', 15, 2)->default(0);
            $table->string('method', 40); // straight_line|declining_balance|units_of_production
            $table->unsignedInteger('useful_life_months')->nullable();
            $table->decimal('useful_life_units', 15, 4)->nullable();
            $table->decimal('declining_rate', 8, 6)->nullable(); // e.g. 0.333333 for ~33%/year
            $table->date('placed_in_service_date');

            $table->foreignId('asset_account_id')->constrained('accounting_accounts')->restrictOnDelete();
            $table->foreignId('accumulated_depreciation_account_id')->constrained('accounting_accounts')->restrictOnDelete();
            $table->foreignId('depreciation_expense_account_id')->constrained('accounting_accounts')->restrictOnDelete();

            $table->string('status', 40)->default('active'); // active|fully_depreciated|disposed
            $table->decimal('accumulated_depreciation', 15, 2)->default(0);
            $table->decimal('units_used', 15, 4)->default(0);

            $table->foreignId('acquisition_journal_entry_id')->nullable()->constrained('accounting_journal_entries')->nullOnDelete();

            $table->date('disposed_at')->nullable();
            $table->decimal('disposal_proceeds', 15, 2)->nullable();
            $table->foreignId('disposal_cash_account_id')->nullable()->constrained('accounting_accounts')->nullOnDelete();
            $table->foreignId('disposal_journal_entry_id')->nullable()->constrained('accounting_journal_entries')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            TenancySchemaHelper::addOrgBranchIndex($table, 'acct_fa_org_branch_idx');
            if (TenancySchemaHelper::usesBranchId()) {
                $table->index(['branch_id', 'status'], 'acct_fa_branch_status_idx');
                $table->index(['branch_id', 'code'], 'acct_fa_branch_code_idx');
            } elseif (TenancySchemaHelper::usesOrganizationId()) {
                $table->index(['organization_id', 'status'], 'acct_fa_org_status_idx');
                $table->index(['organization_id', 'code'], 'acct_fa_org_code_idx');
            } else {
                $table->index('status', 'acct_fa_status_idx');
                $table->index('code', 'acct_fa_code_idx');
            }
        });

        Schema::create('accounting_fixed_asset_schedule_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fixed_asset_id')
                ->constrained('accounting_fixed_assets')
                ->cascadeOnDelete();
            $table->string('period_key', 7); // YYYY-MM
            $table->date('period_date'); // typically month-end
            $table->decimal('amount', 15, 2);
            $table->decimal('units', 15, 4)->nullable();
            $table->decimal('book_value_after', 15, 2)->nullable();
            $table->string('status', 20)->default('pending'); // pending|posted|skipped
            $table->foreignId('journal_entry_id')->nullable()->constrained('accounting_journal_entries')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['fixed_asset_id', 'period_key'], 'acct_fa_sched_asset_period_uq');
            $table->index(['status', 'period_key'], 'acct_fa_sched_status_period_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_fixed_asset_schedule_lines');
        Schema::dropIfExists('accounting_fixed_assets');
    }
};
