<?php

namespace Abdiaziizaweis\Accounting\Services;

use Abdiaziizaweis\Accounting\Contracts\AccountingAuditInterface;
use Abdiaziizaweis\Accounting\Contracts\AccountingContextInterface;
use Abdiaziizaweis\Accounting\Database\Migration\TenancySchemaHelper;
use Abdiaziizaweis\Accounting\Enums\AccountingJournalSource;
use Abdiaziizaweis\Accounting\Enums\DepreciationMethod;
use Abdiaziizaweis\Accounting\Enums\FixedAssetScheduleStatus;
use Abdiaziizaweis\Accounting\Enums\FixedAssetStatus;
use Abdiaziizaweis\Accounting\Models\AccountingAccount;
use Abdiaziizaweis\Accounting\Models\AccountingFixedAsset;
use Abdiaziizaweis\Accounting\Models\AccountingFixedAssetScheduleLine;
use Abdiaziizaweis\Accounting\Support\TenantAccountRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FixedAssetService
{
    public function __construct(
        protected AccountingJournalService $journals,
        protected AccountingPeriodGuard $periodGuard,
        protected DepreciationCalculator $calculator,
    ) {}

    /**
     * @param  array{
     *     name: string,
     *     code?: ?string,
     *     notes?: ?string,
     *     cost: float|string,
     *     salvage_value?: float|string,
     *     method: string|DepreciationMethod,
     *     useful_life_months?: ?int,
     *     useful_life_units?: float|string|null,
     *     declining_rate?: float|string|null,
     *     placed_in_service_date: string|\DateTimeInterface,
     *     asset_account_id?: ?int,
     *     accumulated_depreciation_account_id?: ?int,
     *     depreciation_expense_account_id?: ?int,
     *     capitalize?: bool,
     *     payment_account_id?: ?int,
     *     owner_user_id?: ?int,
     * }  $data
     */
    public function create(array $data): AccountingFixedAsset
    {
        $method = $data['method'] instanceof DepreciationMethod
            ? $data['method']
            : DepreciationMethod::from((string) $data['method']);

        $cost = round((float) $data['cost'], 2);
        $salvage = round((float) ($data['salvage_value'] ?? 0), 2);
        $this->assertCostAndSalvage($cost, $salvage);
        $this->assertMethodInputs($method, $data);

        $assetAccountId = $this->resolveAccountId($data['asset_account_id'] ?? null, 'furniture_and_equipment', 'fixed_assets');
        $accumAccountId = $this->resolveAccountId($data['accumulated_depreciation_account_id'] ?? null, 'accumulated_depreciation');
        $expenseAccountId = $this->resolveAccountId($data['depreciation_expense_account_id'] ?? null, 'depreciation_expense');

        TenantAccountRules::assertAccountsInContext($assetAccountId, $accumAccountId, $expenseAccountId);

        $start = Carbon::parse($data['placed_in_service_date'])->startOfDay();
        $this->periodGuard->assertOpen($start);

        $months = isset($data['useful_life_months']) ? (int) $data['useful_life_months'] : null;
        $decliningRate = isset($data['declining_rate']) && $data['declining_rate'] !== null
            ? (float) $data['declining_rate']
            : ($method === DepreciationMethod::DecliningBalance && $months
                ? $this->calculator->defaultDecliningRate($months)
                : null);

        return DB::transaction(function () use (
            $data,
            $method,
            $cost,
            $salvage,
            $assetAccountId,
            $accumAccountId,
            $expenseAccountId,
            $start,
            $months,
            $decliningRate,
        ) {
            $context = app(AccountingContextInterface::class);
            $orgId = (int) ($data['organization_id'] ?? $context->getOrganizationId());
            $branchId = (int) ($data['branch_id'] ?? $context->getBranchId() ?? 0);

            $asset = AccountingFixedAsset::withoutGlobalScopes()->create(
                TenancySchemaHelper::filterTenantAttributes([
                    'organization_id' => $orgId,
                    'branch_id' => $branchId,
                    'owner_user_id' => $data['owner_user_id'] ?? Auth::id(),
                    'name' => $data['name'],
                    'code' => $data['code'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'cost' => $cost,
                    'salvage_value' => $salvage,
                    'method' => $method,
                    'useful_life_months' => $months,
                    'useful_life_units' => isset($data['useful_life_units']) ? (float) $data['useful_life_units'] : null,
                    'declining_rate' => $decliningRate,
                    'placed_in_service_date' => $start->toDateString(),
                    'asset_account_id' => $assetAccountId,
                    'accumulated_depreciation_account_id' => $accumAccountId,
                    'depreciation_expense_account_id' => $expenseAccountId,
                    'status' => FixedAssetStatus::Active,
                    'accumulated_depreciation' => 0,
                    'units_used' => 0,
                ])
            );

            $this->rebuildPendingSchedule($asset);

            if (! empty($data['capitalize'])) {
                $paymentAccountId = (int) ($data['payment_account_id'] ?? 0);
                if ($paymentAccountId < 1) {
                    throw ValidationException::withMessages([
                        'payment_account_id' => ['payment_account_id is required when capitalize is true.'],
                    ]);
                }
                TenantAccountRules::assertAccountsInContext($paymentAccountId);
                $this->postAcquisition($asset, $paymentAccountId);
            }

            $asset = $asset->fresh(['scheduleLines', 'assetAccount', 'accumulatedDepreciationAccount', 'depreciationExpenseAccount']);
            $this->audit('fixed_asset.created', $asset);

            return $asset;
        });
    }

    public function rebuildPendingSchedule(AccountingFixedAsset $asset): void
    {
        if ($asset->method === DepreciationMethod::UnitsOfProduction) {
            return;
        }

        $hasPosted = $asset->scheduleLines()
            ->where('status', FixedAssetScheduleStatus::Posted)
            ->exists();

        if ($hasPosted) {
            throw ValidationException::withMessages([
                'schedule' => ['Cannot rebuild schedule after depreciation has been posted.'],
            ]);
        }

        $asset->scheduleLines()->delete();

        $rows = $this->calculator->buildSchedule(
            $asset->method,
            (float) $asset->cost,
            (float) $asset->salvage_value,
            Carbon::parse($asset->placed_in_service_date),
            $asset->useful_life_months,
            $asset->declining_rate !== null ? (float) $asset->declining_rate : null,
        );

        foreach ($rows as $row) {
            $asset->scheduleLines()->create([
                'period_key' => $row['period_key'],
                'period_date' => $row['period_date'],
                'amount' => $row['amount'],
                'book_value_after' => $row['book_value_after'],
                'status' => FixedAssetScheduleStatus::Pending,
            ]);
        }
    }

    /**
     * Post all pending schedule lines for a YYYY-MM period across active assets.
     *
     * @return array{posted: int, skipped: int, assets: list<int>}
     */
    public function runPeriod(string $periodKey): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $periodKey)) {
            throw ValidationException::withMessages([
                'period' => ['Period must be YYYY-MM.'],
            ]);
        }

        $posted = 0;
        $skipped = 0;
        $assetIds = [];

        $lines = AccountingFixedAssetScheduleLine::query()
            ->where('period_key', $periodKey)
            ->where('status', FixedAssetScheduleStatus::Pending)
            ->with('fixedAsset')
            ->get();

        foreach ($lines as $line) {
            $asset = $line->fixedAsset;
            if (! $asset || $asset->status !== FixedAssetStatus::Active) {
                $skipped++;

                continue;
            }

            $this->postScheduleLine($asset, $line);
            $posted++;
            $assetIds[] = (int) $asset->id;
        }

        return [
            'posted' => $posted,
            'skipped' => $skipped,
            'assets' => array_values(array_unique($assetIds)),
        ];
    }

    /**
     * Post one units-of-production period for an asset.
     */
    public function depreciateUnits(AccountingFixedAsset $asset, string $periodKey, float $units): AccountingFixedAssetScheduleLine
    {
        if ($asset->method !== DepreciationMethod::UnitsOfProduction) {
            throw ValidationException::withMessages([
                'method' => ['Units depreciation is only for units_of_production assets.'],
            ]);
        }
        if ($asset->status !== FixedAssetStatus::Active) {
            throw ValidationException::withMessages([
                'status' => ['Only active assets can be depreciated.'],
            ]);
        }
        if (! preg_match('/^\d{4}-\d{2}$/', $periodKey)) {
            throw ValidationException::withMessages([
                'period' => ['Period must be YYYY-MM.'],
            ]);
        }

        $existing = $asset->scheduleLines()
            ->where('period_key', $periodKey)
            ->where('status', FixedAssetScheduleStatus::Posted)
            ->exists();
        if ($existing) {
            throw ValidationException::withMessages([
                'period' => ['This period is already posted for the asset.'],
            ]);
        }

        $amount = $this->calculator->unitsAmount(
            (float) $asset->cost,
            (float) $asset->salvage_value,
            (float) $asset->useful_life_units,
            $units,
            (float) $asset->accumulated_depreciation,
        );

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'units' => ['No remaining depreciable value for this asset.'],
            ]);
        }

        return DB::transaction(function () use ($asset, $periodKey, $units, $amount) {
            $periodDate = Carbon::createFromFormat('Y-m', $periodKey)->endOfMonth()->toDateString();
            $line = $asset->scheduleLines()->updateOrCreate(
                ['period_key' => $periodKey],
                [
                    'period_date' => $periodDate,
                    'amount' => $amount,
                    'units' => $units,
                    'status' => FixedAssetScheduleStatus::Pending,
                ]
            );

            $this->postScheduleLine($asset->fresh(), $line->fresh());

            return $line->fresh(['journalEntry']);
        });
    }

    /**
     * @param  array{
     *     disposal_date: string|\DateTimeInterface,
     *     proceeds?: float|string,
     *     cash_account_id?: ?int,
     * }  $data
     */
    public function dispose(AccountingFixedAsset $asset, array $data): AccountingFixedAsset
    {
        if ($asset->status === FixedAssetStatus::Disposed) {
            throw ValidationException::withMessages([
                'status' => ['Asset is already disposed.'],
            ]);
        }

        $date = Carbon::parse($data['disposal_date']);
        $this->periodGuard->assertOpen($date);
        $proceeds = round((float) ($data['proceeds'] ?? 0), 2);
        if ($proceeds < 0) {
            throw ValidationException::withMessages([
                'proceeds' => ['Proceeds cannot be negative.'],
            ]);
        }

        $cashAccountId = isset($data['cash_account_id']) ? (int) $data['cash_account_id'] : null;
        if ($proceeds > 0) {
            if (! $cashAccountId) {
                throw ValidationException::withMessages([
                    'cash_account_id' => ['cash_account_id is required when proceeds > 0.'],
                ]);
            }
            TenantAccountRules::assertAccountsInContext($cashAccountId);
        }

        return DB::transaction(function () use ($asset, $date, $proceeds, $cashAccountId) {
            $asset->scheduleLines()
                ->where('status', FixedAssetScheduleStatus::Pending)
                ->update(['status' => FixedAssetScheduleStatus::Skipped]);

            $cost = (float) $asset->cost;
            $accum = (float) $asset->accumulated_depreciation;
            $book = round($cost - $accum, 2);
            $gainLoss = round($proceeds - $book, 2);

            $lines = [];
            if ($proceeds > 0 && $cashAccountId) {
                $lines[] = [
                    'account_id' => $cashAccountId,
                    'debit' => $proceeds,
                    'credit' => 0,
                    'memo' => 'Disposal proceeds',
                ];
            }
            if ($accum > 0) {
                $lines[] = [
                    'account_id' => (int) $asset->accumulated_depreciation_account_id,
                    'debit' => $accum,
                    'credit' => 0,
                    'memo' => 'Clear accumulated depreciation',
                ];
            }
            if ($gainLoss < 0) {
                $lossAccountId = $this->resolveAccountId(null, 'loss_on_asset_disposal', 'uncategorised_expense');
                $lines[] = [
                    'account_id' => $lossAccountId,
                    'debit' => abs($gainLoss),
                    'credit' => 0,
                    'memo' => 'Loss on disposal',
                ];
            }
            $lines[] = [
                'account_id' => (int) $asset->asset_account_id,
                'debit' => 0,
                'credit' => $cost,
                'memo' => 'Clear asset cost',
            ];
            if ($gainLoss > 0) {
                $gainAccountId = $this->resolveAccountId(null, 'gain_on_asset_disposal', 'other_income');
                $lines[] = [
                    'account_id' => $gainAccountId,
                    'debit' => 0,
                    'credit' => $gainLoss,
                    'memo' => 'Gain on disposal',
                ];
            }

            $context = app(AccountingContextInterface::class);
            $entry = $this->journals->createFromMapping(
                TenancySchemaHelper::filterTenantAttributes([
                    'organization_id' => $asset->organization_id ?? $context->getOrganizationId(),
                    'branch_id' => $asset->branch_id ?? $context->getBranchId(),
                    'owner_user_id' => $asset->owner_user_id,
                    'journal_date' => $date->toDateString(),
                    'description' => 'Dispose fixed asset: '.$asset->name,
                    'reference' => 'FA-DISP-'.$asset->id,
                    'source' => AccountingJournalSource::AssetDisposal,
                ]),
                $lines
            );

            $asset->forceFill([
                'status' => FixedAssetStatus::Disposed,
                'disposed_at' => $date->toDateString(),
                'disposal_proceeds' => $proceeds,
                'disposal_cash_account_id' => $cashAccountId,
                'disposal_journal_entry_id' => $entry->id,
            ])->save();

            $asset = $asset->fresh(['disposalJournalEntry.lines', 'scheduleLines']);
            $this->audit('fixed_asset.disposed', $asset, [
                'proceeds' => $proceeds,
                'book_value' => $book,
                'gain_loss' => $gainLoss,
            ]);

            return $asset;
        });
    }

    protected function postScheduleLine(AccountingFixedAsset $asset, AccountingFixedAssetScheduleLine $line): void
    {
        if ($line->status === FixedAssetScheduleStatus::Posted) {
            return;
        }

        $amount = round((float) $line->amount, 2);
        if ($amount <= 0) {
            $line->update(['status' => FixedAssetScheduleStatus::Skipped]);

            return;
        }

        $remaining = $asset->remainingDepreciable();
        if ($amount > $remaining) {
            $amount = $remaining;
        }
        if ($amount <= 0) {
            $line->update(['status' => FixedAssetScheduleStatus::Skipped]);
            $asset->forceFill(['status' => FixedAssetStatus::FullyDepreciated])->save();

            return;
        }

        $this->periodGuard->assertOpen($line->period_date);

        $context = app(AccountingContextInterface::class);
        $entry = $this->journals->createFromMapping(
            TenancySchemaHelper::filterTenantAttributes([
                'organization_id' => $asset->organization_id ?? $context->getOrganizationId(),
                'branch_id' => $asset->branch_id ?? $context->getBranchId(),
                'owner_user_id' => $asset->owner_user_id,
                'journal_date' => Carbon::parse($line->period_date)->toDateString(),
                'description' => 'Depreciation: '.$asset->name.' ('.$line->period_key.')',
                'reference' => 'FA-DEP-'.$asset->id.'-'.$line->period_key,
                'source' => AccountingJournalSource::Depreciation,
            ]),
            [
                [
                    'account_id' => (int) $asset->depreciation_expense_account_id,
                    'debit' => $amount,
                    'credit' => 0,
                    'memo' => 'Depreciation expense',
                ],
                [
                    'account_id' => (int) $asset->accumulated_depreciation_account_id,
                    'debit' => 0,
                    'credit' => $amount,
                    'memo' => 'Accumulated depreciation',
                ],
            ]
        );

        $newAccum = round((float) $asset->accumulated_depreciation + $amount, 2);
        $unitsUsed = (float) $asset->units_used + (float) ($line->units ?? 0);

        $line->update([
            'amount' => $amount,
            'book_value_after' => round((float) $asset->cost - $newAccum, 2),
            'status' => FixedAssetScheduleStatus::Posted,
            'journal_entry_id' => $entry->id,
            'posted_at' => now(),
        ]);

        $status = FixedAssetStatus::Active;
        if (round((float) $asset->cost - $newAccum - (float) $asset->salvage_value, 2) <= 0.005) {
            $status = FixedAssetStatus::FullyDepreciated;
        }

        $asset->forceFill([
            'accumulated_depreciation' => $newAccum,
            'units_used' => $unitsUsed,
            'status' => $status,
        ])->save();

        $this->audit('fixed_asset.depreciated', $asset, [
            'period_key' => $line->period_key,
            'amount' => $amount,
            'journal_entry_id' => (int) $entry->id,
        ]);
    }

    protected function postAcquisition(AccountingFixedAsset $asset, int $paymentAccountId): void
    {
        $context = app(AccountingContextInterface::class);
        $entry = $this->journals->createFromMapping(
            TenancySchemaHelper::filterTenantAttributes([
                'organization_id' => $asset->organization_id ?? $context->getOrganizationId(),
                'branch_id' => $asset->branch_id ?? $context->getBranchId(),
                'owner_user_id' => $asset->owner_user_id,
                'journal_date' => Carbon::parse($asset->placed_in_service_date)->toDateString(),
                'description' => 'Acquire fixed asset: '.$asset->name,
                'reference' => 'FA-ACQ-'.$asset->id,
                'source' => AccountingJournalSource::Manual,
            ]),
            [
                [
                    'account_id' => (int) $asset->asset_account_id,
                    'debit' => (float) $asset->cost,
                    'credit' => 0,
                    'memo' => 'Capitalize asset',
                ],
                [
                    'account_id' => $paymentAccountId,
                    'debit' => 0,
                    'credit' => (float) $asset->cost,
                    'memo' => 'Payment for asset',
                ],
            ]
        );

        $asset->forceFill(['acquisition_journal_entry_id' => $entry->id])->save();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function assertMethodInputs(DepreciationMethod $method, array $data): void
    {
        if ($method === DepreciationMethod::UnitsOfProduction) {
            if (! isset($data['useful_life_units']) || (float) $data['useful_life_units'] <= 0) {
                throw ValidationException::withMessages([
                    'useful_life_units' => ['useful_life_units is required for units_of_production.'],
                ]);
            }

            return;
        }

        if (! isset($data['useful_life_months']) || (int) $data['useful_life_months'] < 1) {
            throw ValidationException::withMessages([
                'useful_life_months' => ['useful_life_months is required for this method.'],
            ]);
        }
    }

    protected function assertCostAndSalvage(float $cost, float $salvage): void
    {
        if ($cost <= 0) {
            throw ValidationException::withMessages(['cost' => ['Cost must be greater than zero.']]);
        }
        if ($salvage < 0) {
            throw ValidationException::withMessages(['salvage_value' => ['Salvage cannot be negative.']]);
        }
        if ($salvage >= $cost) {
            throw ValidationException::withMessages(['salvage_value' => ['Salvage must be less than cost.']]);
        }
    }

    protected function resolveAccountId(?int $explicitId, string ...$keyNames): int
    {
        if ($explicitId) {
            if (! TenantAccountRules::accountBelongsToContext($explicitId)) {
                throw ValidationException::withMessages([
                    'account_id' => ["Account {$explicitId} was not found in the current accounting context."],
                ]);
            }

            return $explicitId;
        }

        foreach ($keyNames as $key) {
            $query = AccountingAccount::withoutGlobalScopes()
                ->where('key_name', $key)
                ->whereNull('deleted_at');
            TenantAccountRules::scopeQuery($query);
            $id = $query->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        throw ValidationException::withMessages([
            'account_id' => ['Missing chart account. Run accounting:bootstrap or pass account ids. Keys tried: '.implode(', ', $keyNames)],
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function audit(string $event, AccountingFixedAsset $asset, array $extra = []): void
    {
        app(AccountingAuditInterface::class)->log(
            $event,
            'AccountingFixedAsset',
            (int) $asset->id,
            array_merge([
                'name' => $asset->name,
                'cost' => (float) $asset->cost,
                'status' => $asset->status->value,
                'accumulated_depreciation' => (float) $asset->accumulated_depreciation,
            ], $extra),
            Auth::id() ? (int) Auth::id() : null,
        );
    }
}
