<?php

namespace Abdiaziizaweis\Accounting\Models;

use Abdiaziizaweis\Accounting\Enums\FixedAssetScheduleStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingFixedAssetScheduleLine extends Model
{
    protected $table = 'accounting_fixed_asset_schedule_lines';

    protected $fillable = [
        'fixed_asset_id',
        'period_key',
        'period_date',
        'amount',
        'units',
        'book_value_after',
        'status',
        'journal_entry_id',
        'posted_at',
    ];

    protected $casts = [
        'period_date' => 'date',
        'amount' => 'decimal:2',
        'units' => 'decimal:4',
        'book_value_after' => 'decimal:2',
        'status' => FixedAssetScheduleStatus::class,
        'posted_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function fixedAsset(): BelongsTo
    {
        return $this->belongsTo(AccountingFixedAsset::class, 'fixed_asset_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(AccountingJournalEntry::class, 'journal_entry_id');
    }
}
