<?php

namespace Abdiaziizaweis\Accounting\Tests;

use Abdiaziizaweis\Accounting\Enums\DepreciationMethod;
use Abdiaziizaweis\Accounting\Enums\FixedAssetScheduleStatus;
use Abdiaziizaweis\Accounting\Enums\FixedAssetStatus;
use Abdiaziizaweis\Accounting\Models\AccountingAccount;
use Abdiaziizaweis\Accounting\Models\AccountingFixedAsset;
use Abdiaziizaweis\Accounting\Models\AccountingJournalEntry;
use Abdiaziizaweis\Accounting\Services\AccountingMappingSeeder;
use Abdiaziizaweis\Accounting\Services\DepreciationCalculator;
use Abdiaziizaweis\Accounting\Services\FixedAssetService;
use Illuminate\Support\Carbon;

class FixedAssetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app(AccountingMappingSeeder::class)->seedDefaultsForBranch(0, 0);
    }

    public function test_straight_line_schedule_and_run_posts_journal(): void
    {
        $asset = app(FixedAssetService::class)->create([
            'name' => 'Desk',
            'cost' => 1200,
            'salvage_value' => 0,
            'method' => DepreciationMethod::StraightLine,
            'useful_life_months' => 12,
            'placed_in_service_date' => '2026-01-15',
        ]);

        $this->assertSame(12, $asset->scheduleLines()->count());
        $this->assertEquals(100.0, (float) $asset->scheduleLines()->first()->amount);

        $period = $asset->scheduleLines()->orderBy('period_date')->first()->period_key;
        $result = app(FixedAssetService::class)->runPeriod($period);

        $this->assertSame(1, $result['posted']);
        $asset->refresh();
        $this->assertEquals(100.0, (float) $asset->accumulated_depreciation);
        $this->assertSame(FixedAssetScheduleStatus::Posted, $asset->scheduleLines()->where('period_key', $period)->first()->status);
        $this->assertSame(1, AccountingJournalEntry::withoutGlobalScopes()->where('source', 'depreciation')->count());
    }

    public function test_capitalize_posts_acquisition_journal(): void
    {
        $bankId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'bank')->value('id');

        $asset = app(FixedAssetService::class)->create([
            'name' => 'Laptop',
            'cost' => 900,
            'salvage_value' => 0,
            'method' => DepreciationMethod::StraightLine,
            'useful_life_months' => 36,
            'placed_in_service_date' => '2026-02-01',
            'capitalize' => true,
            'payment_account_id' => $bankId,
        ]);

        $this->assertNotNull($asset->acquisition_journal_entry_id);
        $entry = AccountingJournalEntry::withoutGlobalScopes()->with('lines')->find($asset->acquisition_journal_entry_id);
        $this->assertEquals(900.0, (float) $entry->amount);
    }

    public function test_units_of_production_depreciation(): void
    {
        $asset = app(FixedAssetService::class)->create([
            'name' => 'Printer',
            'cost' => 5000,
            'salvage_value' => 0,
            'method' => DepreciationMethod::UnitsOfProduction,
            'useful_life_units' => 100000,
            'placed_in_service_date' => '2026-01-01',
        ]);

        $this->assertSame(0, $asset->scheduleLines()->count());

        $line = app(FixedAssetService::class)->depreciateUnits($asset, '2026-01', 8000);
        $this->assertEquals(400.0, (float) $line->amount);
        $asset->refresh();
        $this->assertEquals(400.0, (float) $asset->accumulated_depreciation);
        $this->assertEquals(8000.0, (float) $asset->units_used);
    }

    public function test_dispose_with_loss_clears_asset(): void
    {
        $asset = app(FixedAssetService::class)->create([
            'name' => 'Chair',
            'cost' => 1000,
            'salvage_value' => 0,
            'method' => DepreciationMethod::StraightLine,
            'useful_life_months' => 10,
            'placed_in_service_date' => '2026-01-01',
        ]);

        $first = $asset->scheduleLines()->orderBy('period_date')->first();
        app(FixedAssetService::class)->runPeriod($first->period_key);
        $asset->refresh();

        $bankId = (int) AccountingAccount::withoutGlobalScopes()->where('key_name', 'bank')->value('id');
        $disposed = app(FixedAssetService::class)->dispose($asset, [
            'disposal_date' => '2026-06-30',
            'proceeds' => 50,
            'cash_account_id' => $bankId,
        ]);

        $this->assertSame(FixedAssetStatus::Disposed, $disposed->status);
        $this->assertNotNull($disposed->disposal_journal_entry_id);
        $this->assertSame(
            0,
            $disposed->scheduleLines()->where('status', FixedAssetScheduleStatus::Pending)->count()
        );
    }

    public function test_declining_balance_calculator_builds_rows(): void
    {
        $rows = app(DepreciationCalculator::class)->buildSchedule(
            DepreciationMethod::DecliningBalance,
            10000,
            1000,
            Carbon::parse('2026-01-01'),
            36,
            null,
        );

        $this->assertNotEmpty($rows);
        $this->assertGreaterThan(0, $rows[0]['amount']);
        $last = $rows[array_key_last($rows)];
        $this->assertEqualsWithDelta(1000.0, $last['book_value_after'], 0.05);
    }

    public function test_fully_depreciates_after_all_periods(): void
    {
        $asset = app(FixedAssetService::class)->create([
            'name' => 'Short life',
            'cost' => 300,
            'salvage_value' => 0,
            'method' => DepreciationMethod::StraightLine,
            'useful_life_months' => 3,
            'placed_in_service_date' => '2026-01-01',
        ]);

        foreach ($asset->scheduleLines()->orderBy('period_date')->get() as $line) {
            app(FixedAssetService::class)->runPeriod($line->period_key);
        }

        $asset->refresh();
        $this->assertEquals(300.0, (float) $asset->accumulated_depreciation);
        $this->assertSame(FixedAssetStatus::FullyDepreciated, $asset->status);
        $this->assertSame(1, AccountingFixedAsset::query()->where('status', 'fully_depreciated')->count());
    }
}
