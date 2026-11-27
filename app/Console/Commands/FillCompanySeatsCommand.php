<?php

namespace App\Console\Commands;

use App\Services\Equb\CompanySeatService;
use Illuminate\Console\Command;

/**
 * Fill the empty seats of every Group Equb whose member closing time has
 * passed. Scheduled every minute in routes/console.php; safe to run by hand.
 */
class FillCompanySeatsCommand extends Command
{
    protected $signature = 'equb:fill-company-seats';

    protected $description = 'Add company-funded seats to Group Equbs whose member closing time has passed';

    public function handle(CompanySeatService $service): int
    {
        $result = $service->fillDue();

        $this->info("Checked {$result['groups']} group(s), added {$result['seats']} company seat(s).");

        return self::SUCCESS;
    }
}
