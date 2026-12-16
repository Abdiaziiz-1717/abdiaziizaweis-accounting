<?php

namespace Abdiaziizaweis\Accounting\Console;

use Abdiaziizaweis\Accounting\Services\FixedAssetService;
use Illuminate\Console\Command;

class DepreciateCommand extends Command
{
    protected $signature = 'accounting:depreciate
                            {--period= : Period to post as YYYY-MM (default: current month)}';

    protected $description = 'Post pending fixed-asset depreciation schedule lines for a period';

    public function handle(FixedAssetService $assets): int
    {
        $period = (string) ($this->option('period') ?: now()->format('Y-m'));

        try {
            $result = $assets->runPeriod($period);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first() ?: 'Depreciation run failed.');

            return self::FAILURE;
        }

        $this->info("Period {$period}: posted {$result['posted']}, skipped {$result['skipped']}.");

        if ($result['assets'] !== []) {
            $this->line('Assets: '.implode(', ', $result['assets']));
        }

        return self::SUCCESS;
    }
}
