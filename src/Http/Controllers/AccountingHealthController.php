<?php

namespace Abdiaziizaweis\Accounting\Http\Controllers;

use Abdiaziizaweis\Accounting\Enums\AccountingTransactionStatus;
use Abdiaziizaweis\Accounting\Http\Traits\ApiResponseTrait;
use Abdiaziizaweis\Accounting\Models\AccountingAccount;
use Abdiaziizaweis\Accounting\Models\AccountingBranchSetting;
use Abdiaziizaweis\Accounting\Models\AccountingJournalEntry;
use Abdiaziizaweis\Accounting\Models\AccountingOperationMapping;
use Abdiaziizaweis\Accounting\Models\AccountingTransaction;
use Abdiaziizaweis\Accounting\Support\TenantQuery;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

class AccountingHealthController extends Controller
{
    use ApiResponseTrait;

    public function index()
    {
        $unmappedQuery = TenantQuery::apply(
            AccountingTransaction::withoutGlobalScopes()->where('status', AccountingTransactionStatus::NotMapped)
        );

        $unmappedCount = (int) $unmappedQuery->count();

        $oldestUnmapped = (clone $unmappedQuery)
            ->orderBy('created_at')
            ->value('created_at');

        $oldestUnmappedDays = null;
        if ($oldestUnmapped !== null) {
            $oldestUnmappedDays = (int) Carbon::parse($oldestUnmapped)->diffInDays(now());
        }

        $lastJournalDate = TenantQuery::apply(
            AccountingJournalEntry::withoutGlobalScopes()
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', 'active');
                })
        )->max('journal_date');

        $settings = TenantQuery::apply(AccountingBranchSetting::withoutGlobalScopes())
            ->orderBy('id')
            ->first();

        $enabledOperationMappings = (int) TenantQuery::apply(
            AccountingOperationMapping::withoutGlobalScopes()->where('is_enabled', true)
        )->count();

        $disabledMappings = (int) TenantQuery::apply(
            AccountingOperationMapping::withoutGlobalScopes()->where('is_enabled', false)
        )->count();

        $totalAccounts = (int) TenantQuery::apply(
            AccountingAccount::withoutGlobalScopes()->whereNull('deleted_at')
        )->count();

        $awaitingHostMappings = $enabledOperationMappings === 0;
        $status = $awaitingHostMappings
            ? 'ok'
            : $this->deriveStatus($unmappedCount, $oldestUnmappedDays, $disabledMappings);

        return $this->successResponse([
            'status' => $status,
            'mappings_configured' => ! $awaitingHostMappings,
            'note' => $awaitingHostMappings
                ? 'No enabled operation mappings yet. Unmapped transactions are expected until the host saves mapping lines.'
                : null,
            'unmapped_transactions' => $unmappedCount,
            'oldest_unmapped_days' => $oldestUnmappedDays,
            'last_journal_entry_date' => $lastJournalDate
                ? Carbon::parse($lastJournalDate)->toDateString()
                : null,
            'books_closed' => (bool) ($settings?->close_the_books),
            'closing_date' => $settings?->closing_date
                ? Carbon::parse($settings->closing_date)->toDateString()
                : null,
            'total_accounts' => $totalAccounts,
            'disabled_mappings' => $disabledMappings,
        ], 'Accounting health summary');
    }

    protected function deriveStatus(int $unmappedCount, ?int $oldestUnmappedDays, int $disabledMappings): string
    {
        if ($unmappedCount >= 10 || ($oldestUnmappedDays !== null && $oldestUnmappedDays > 7)) {
            return 'critical';
        }

        if ($unmappedCount > 0 || $disabledMappings > 0) {
            return 'warning';
        }

        return 'ok';
    }
}
