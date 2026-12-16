<?php

namespace Abdiaziizaweis\Accounting\Models;

use Abdiaziizaweis\Accounting\Enums\DepreciationMethod;
use Abdiaziizaweis\Accounting\Enums\FixedAssetStatus;
use Abdiaziizaweis\Accounting\Models\Concerns\BelongsToAccountingContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountingFixedAsset extends Model
{
    use BelongsToAccountingContext;
    use SoftDeletes;

    protected $table = 'accounting_fixed_assets';

    protected $fillable = [
        'organization_id',
        'branch_id',
        'owner_user_id',
        'name',
        'code',
        'notes',
        'cost',
        'salvage_value',
        'method',
        'useful_life_months',
        'useful_life_units',
        'declining_rate',
        'placed_in_service_date',
        'asset_account_id',
        'accumulated_depreciation_account_id',
        'depreciation_expense_account_id',
        'status',
        'accumulated_depreciation',
        'units_used',
        'acquisition_journal_entry_id',
        'disposed_at',
        'disposal_proceeds',
        'disposal_cash_account_id',
        'disposal_journal_entry_id',
    ];

    protected $casts = [
        'cost' => 'decimal:2',
        'salvage_value' => 'decimal:2',
        'method' => DepreciationMethod::class,
        'useful_life_months' => 'integer',
        'useful_life_units' => 'decimal:4',
        'declining_rate' => 'decimal:6',
        'placed_in_service_date' => 'date',
        'status' => FixedAssetStatus::class,
        'accumulated_depreciation' => 'decimal:2',
        'units_used' => 'decimal:4',
        'disposed_at' => 'date',
        'disposal_proceeds' => 'decimal:2',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function bookValue(): float
    {
        return round((float) $this->cost - (float) $this->accumulated_depreciation, 2);
    }

    public function depreciableBase(): float
    {
        return round(max(0, (float) $this->cost - (float) $this->salvage_value), 2);
    }

    public function remainingDepreciable(): float
    {
        return round(max(0, $this->bookValue() - (float) $this->salvage_value), 2);
    }

    public function isActive(): bool
    {
        return $this->status === FixedAssetStatus::Active;
    }

    public function scheduleLines(): HasMany
    {
        return $this->hasMany(AccountingFixedAssetScheduleLine::class, 'fixed_asset_id')
            ->orderBy('period_date');
    }

    public function assetAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'asset_account_id');
    }

    public function accumulatedDepreciationAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'accumulated_depreciation_account_id');
    }

    public function depreciationExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'depreciation_expense_account_id');
    }

    public function disposalCashAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'disposal_cash_account_id');
    }

    public function acquisitionJournalEntry(): BelongsTo
    {
        return $this->belongsTo(AccountingJournalEntry::class, 'acquisition_journal_entry_id');
    }

    public function disposalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(AccountingJournalEntry::class, 'disposal_journal_entry_id');
    }

    public function owner(): BelongsTo
    {
        $model = config('accounting.models.user', \App\Models\User::class);

        return $this->belongsTo($model, 'owner_user_id');
    }
}
