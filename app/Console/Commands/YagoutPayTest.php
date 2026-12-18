<?php

namespace App\Console\Commands;

use App\Services\Payments\Gateways\YagoutPayGateway;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Console\Command;

/**
 * Talk to YagoutPay from the server, without the apps.
 *
 *   php artisan yagoutpay:test                          settings and access token
 *   php artisan yagoutpay:test --create --amount=25     open a checkout session, print its page
 *   php artisan yagoutpay:test --status=YAGOUTPAY-TEST-...
 *                                                       ask the status of a reference
 *
 * A test session uses a YAGOUTPAY-TEST- reference, which no contribution
 * carries, so nothing in Equb is ever credited by it.
 */
class YagoutPayTest extends Command
{
    protected $signature = 'yagoutpay:test {--create} {--amount=25} {--phone=} {--status=}';

    protected $description = 'Check the YagoutPay hosted checkout integration (settings, token, session, status)';

    public function handle(PaymentGatewayManager $gateways): int
    {
        $g = $gateways->tryGet('yagoutpay');

        if (! $g instanceof YagoutPayGateway) {
            $this->error('The yagoutpay gateway is not registered (config/payments.php).');

            return self::FAILURE;
        }

        if (! $g->isConfigured()) {
            $this->error('YagoutPay is registered but not configured. Set YAGOUTPAY_BASE_URL, YAGOUTPAY_CLIENT_ID, YAGOUTPAY_CLIENT_SECRET.');

            return self::FAILURE;
        }

        $this->info('1. Settings: OK');
        $this->line('   Base URL:      '.$g->setting('BASE_URL'));
        $this->line('   Mode:          '.($g->isSandbox() ? 'SANDBOX (simulated, no real money)' : 'LIVE'));
        $this->line('   Return URL:    '.$g->returnUrl());
        $this->line('   Webhook URL:   '.$g->webhookUrl().'  (register this in the YagoutPay portal)');
        $this->line('   Webhook secret: '.((string) $g->setting('WEBHOOK_SECRET') !== '' ? 'set' : 'not set (optional: webhooks only trigger a status check)'));
        $this->line('   Shown in apps: '.($gateways->isListed('yagoutpay') ? 'yes' : 'no (YAGOUTPAY_SHOW_IN_APPS=off)'));

        try {
            $token = $g->accessToken(true);
        } catch (\Throwable $e) {
            $this->error('2. Access token: FAILED - '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('2. Access token: OK ('.substr($token, 0, 10).'...)');

        if ($ref = $this->option('status')) {
            $this->line(json_encode($g->verifyPayment($ref), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if (! $this->option('create')) {
            $this->line('Add --create --amount=25 to open a test checkout session.');

            return self::SUCCESS;
        }

        $amount = round((float) $this->option('amount'), 2);
        $ref = 'YAGOUTPAY-TEST-'.now()->format('ymdHis');

        if (! $g->isSandbox() && ! $this->confirm("These are LIVE keys. Open a real {$amount} ETB session ({$ref})?", false)) {
            return self::SUCCESS;
        }

        try {
            $payload = $g->createOrder($ref, $amount, 'Niya integration test', $this->option('phone') ?: null);
        } catch (\Throwable $e) {
            $this->error('3. Checkout session: FAILED - '.$e->getMessage().' (details in storage/logs/laravel.log)');

            return self::FAILURE;
        }

        $this->info('3. Checkout session: created');
        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->line("\nOpen checkout_url in a browser and pay (sandbox: pick Telebirr or CBE MB, any valid phone).");
        $this->line("About 10 seconds later, run:\n  php artisan yagoutpay:test --status={$ref}");

        return self::SUCCESS;
    }
}
