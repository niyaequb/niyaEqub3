<?php

namespace App\Console\Commands;

use App\Services\Auth\OtpService;
use Illuminate\Console\Command;

/**
 * Re-send verification codes whose SMS has not got through yet, switching
 * between SMS providers. Scheduled every minute in routes/console.php.
 */
class RetryOtpDeliveriesCommand extends Command
{
    protected $signature = 'otp:retry-deliveries';

    protected $description = 'Retry verification-code SMS that failed to send';

    public function handle(OtpService $otp): int
    {
        $result = $otp->retryPending();

        if ($result['tried'] > 0) {
            $this->info("Retried {$result['tried']} code(s): {$result['delivered']} delivered, {$result['gave_up']} gave up.");
        }

        return self::SUCCESS;
    }
}
