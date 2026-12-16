<?php

namespace Abdiaziizaweis\Accounting\Services;

use Abdiaziizaweis\Accounting\Enums\DepreciationMethod;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Builds period depreciation amounts for calendar methods, and unit-based amounts.
 *
 * @phpstan-type ScheduleRow array{period_key: string, period_date: string, amount: float, book_value_after: float}
 */
class DepreciationCalculator
{
    /**
     * Pre-build schedule rows for straight-line and declining-balance.
     * Units-of-production returns [] (lines are created when units are posted).
     *
     * @return list<ScheduleRow>
     */
    public function buildSchedule(
        DepreciationMethod $method,
        float $cost,
        float $salvage,
        Carbon $startDate,
        ?int $usefulLifeMonths = null,
        ?float $decliningRate = null,
    ): array {
        $cost = round($cost, 2);
        $salvage = round(max(0, $salvage), 2);
        if ($cost <= 0) {
            throw ValidationException::withMessages(['cost' => ['Cost must be greater than zero.']]);
        }
        if ($salvage >= $cost) {
            throw ValidationException::withMessages(['salvage_value' => ['Salvage must be less than cost.']]);
        }

        return match ($method) {
            DepreciationMethod::StraightLine => $this->straightLine($cost, $salvage, $startDate, $usefulLifeMonths),
            DepreciationMethod::DecliningBalance => $this->decliningBalance($cost, $salvage, $startDate, $usefulLifeMonths, $decliningRate),
            DepreciationMethod::UnitsOfProduction => [],
        };
    }

    /**
     * Amount for one units-of-production period.
     */
    public function unitsAmount(
        float $cost,
        float $salvage,
        float $usefulLifeUnits,
        float $unitsThisPeriod,
        float $alreadyAccumulated,
    ): float {
        if ($usefulLifeUnits <= 0) {
            throw ValidationException::withMessages([
                'useful_life_units' => ['Useful life units must be greater than zero.'],
            ]);
        }
        if ($unitsThisPeriod <= 0) {
            throw ValidationException::withMessages([
                'units' => ['Units for the period must be greater than zero.'],
            ]);
        }

        $rate = ($cost - $salvage) / $usefulLifeUnits;
        $raw = round($unitsThisPeriod * $rate, 2);
        $remaining = round(max(0, $cost - $salvage - $alreadyAccumulated), 2);

        return min($raw, $remaining);
    }

    /**
     * Default annual declining rate = 2 / years (double-declining).
     */
    public function defaultDecliningRate(int $usefulLifeMonths): float
    {
        $years = max(1, $usefulLifeMonths / 12);

        return round(2 / $years, 6);
    }

    /**
     * @return list<ScheduleRow>
     */
    protected function straightLine(float $cost, float $salvage, Carbon $start, ?int $months): array
    {
        $months = (int) $months;
        if ($months < 1) {
            throw ValidationException::withMessages([
                'useful_life_months' => ['Useful life (months) is required for straight-line.'],
            ]);
        }

        $base = round($cost - $salvage, 2);
        $monthly = round($base / $months, 2);
        $rows = [];
        $accum = 0.0;
        $cursor = $start->copy()->startOfMonth();

        for ($i = 1; $i <= $months; $i++) {
            $amount = $i === $months
                ? round($base - $accum, 2)
                : $monthly;
            $accum = round($accum + $amount, 2);
            $periodEnd = $cursor->copy()->endOfMonth();
            $rows[] = [
                'period_key' => $periodEnd->format('Y-m'),
                'period_date' => $periodEnd->toDateString(),
                'amount' => $amount,
                'book_value_after' => round($cost - $accum, 2),
            ];
            $cursor->addMonth();
        }

        return $rows;
    }

    /**
     * Monthly declining balance using annual rate / 12, capped at salvage.
     *
     * @return list<ScheduleRow>
     */
    protected function decliningBalance(
        float $cost,
        float $salvage,
        Carbon $start,
        ?int $months,
        ?float $decliningRate,
    ): array {
        $months = (int) $months;
        if ($months < 1) {
            throw ValidationException::withMessages([
                'useful_life_months' => ['Useful life (months) is required for declining balance.'],
            ]);
        }

        $annualRate = $decliningRate !== null && $decliningRate > 0
            ? (float) $decliningRate
            : $this->defaultDecliningRate($months);
        $monthlyRate = $annualRate / 12;

        $rows = [];
        $book = $cost;
        $accum = 0.0;
        $cursor = $start->copy()->startOfMonth();
        $maxPeriods = $months + 12; // safety for residual catch-up

        for ($i = 0; $i < $maxPeriods; $i++) {
            $remaining = round($book - $salvage, 2);
            if ($remaining <= 0.005) {
                break;
            }

            $isLastScheduled = ($i + 1) >= $months;
            $amount = $isLastScheduled
                ? $remaining
                : round(min($remaining, $book * $monthlyRate), 2);

            if ($amount <= 0) {
                break;
            }

            $accum = round($accum + $amount, 2);
            $book = round($cost - $accum, 2);
            $periodEnd = $cursor->copy()->endOfMonth();
            $rows[] = [
                'period_key' => $periodEnd->format('Y-m'),
                'period_date' => $periodEnd->toDateString(),
                'amount' => $amount,
                'book_value_after' => $book,
            ];
            $cursor->addMonth();

            if ($isLastScheduled) {
                break;
            }
        }

        return $rows;
    }
}
