<?php

namespace Abdiaziizaweis\Accounting\Audit;

use Abdiaziizaweis\Accounting\Contracts\AccountingAuditInterface;
use Illuminate\Support\Facades\Log;

class NullAccountingAudit implements AccountingAuditInterface
{
    /**
     * High-risk events still written to the Laravel log when the null driver is active.
     *
     * @var list<string>
     */
    protected const HIGH_RISK_EVENTS = [
        'transaction.voided',
        'transaction.unmapped',
        'transaction.mapped',
        'journal.voided',
        'settings.closed',
        'settings.reopened',
        'period.closed',
        'period.reopened',
        'fixed_asset.created',
        'fixed_asset.depreciated',
        'fixed_asset.disposed',
    ];

    public function log(
        string $event,
        string $entityType,
        int $entityId,
        array $context = [],
        ?int $userId = null,
    ): void {
        if (! (bool) config('accounting.audit.log_high_risk_when_null', true)) {
            return;
        }

        if (! in_array($event, self::HIGH_RISK_EVENTS, true)) {
            return;
        }

        Log::info('accounting.'.$event, [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'user_id' => $userId,
            'context' => $context,
        ]);
    }
}
