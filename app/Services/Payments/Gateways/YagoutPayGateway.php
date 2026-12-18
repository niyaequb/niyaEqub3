<?php

namespace App\Services\Payments\Gateways;

use App\Contracts\HandlesCustomerReturn;
use App\Contracts\PaymentGateway;
use App\Models\PaymentGatewayOrder;
use App\Services\EnvService;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * YagoutPay: hosted checkout (Telebirr, CBE MB, Awash and more on one page).
 *
 * THE SAME SHAPE AS ETHSWITCH (NpgGateway)
 *
 *     POST auth/token                      publishable + secret key -> Bearer (1 hour, cached)
 *     POST checkout/sessions               our reference as requestId -> { sessionId, checkoutUrl }
 *     checkoutUrl                          the member pays on YagoutPay's page, inside the app
 *     success / fail / cancel URL          all three are /payment/yagoutpay/return?requestId=...
 *     GET  checkout/sessions/by-request/   we ASK YagoutPay, and only then credit
 *
 * So the phone app needs no new screen: kind `web_checkout` opens the page in
 * the same in-app payment screen EthSwitch uses, and that screen closes itself
 * as soon as the page reaches /payment/yagoutpay/return. All three return URLs
 * share that path on purpose, because the app spots the return by its path.
 *
 * SANDBOX AND LIVE
 *
 * Only the base URL and the keys differ:
 *     sandbox  https://portal.yagoutpay.com/api/sandbox/v1   yp_pk_test_ / yp_sk_test_
 *     live     https://portal.yagoutpay.com/api/v1           live keys
 * Test keys fail on live and live keys fail on sandbox, deliberately.
 *
 * FAILING CLOSED
 *
 *     completed                 paid, if requestId and amount are ours
 *     cancelled                 the member cancelled on the page: failed
 *     failed / expired          NOT final. YagoutPay keep asking the wallet for a
 *                               few hours and can still send a success. Left
 *                               pending (answered, so the member may pay again)
 *                               until YAGOUTPAY_LATE_SUCCESS_HOURS have passed.
 *     open                      never paid; abandoned once older than the session
 *     pending, anything else    leave it pending
 *
 * Webhooks only make us ask. A webhook is never proof, as their own docs say.
 */
class YagoutPayGateway implements HandlesCustomerReturn, PaymentGateway
{
    protected EnvService $env;

    /** @var array<string, mixed> */
    protected array $config;

    public function __construct(EnvService $env, array $config = [])
    {
        $this->env = $env;
        $this->config = $config;
    }

    // ---------------------------------------------------------------------
    // Identity and settings
    // ---------------------------------------------------------------------

    public function slug(): string
    {
        return 'yagoutpay';
    }

    public function displayName(): string
    {
        return $this->config['name'] ?? 'YagoutPay';
    }

    protected function envPrefix(): string
    {
        return $this->config['env_prefix'] ?? 'YAGOUTPAY';
    }

    public function setting(string $key, ?string $default = null): ?string
    {
        $value = $this->env->get($this->envPrefix().'_'.$key, $default);

        return $value === null ? $default : trim((string) $value);
    }

    public function isConfigured(): bool
    {
        foreach (['BASE_URL', 'CLIENT_ID', 'CLIENT_SECRET'] as $key) {
            if ((string) $this->setting($key) === '') {
                return false;
            }
        }

        return true;
    }

    /** The status API needs nothing beyond what creating a session needs. */
    public function canVerifySettlement(): bool
    {
        return $this->isConfigured();
    }

    /** True while the keys are sandbox keys: nothing real is charged. */
    public function isSandbox(): bool
    {
        return str_contains((string) $this->setting('BASE_URL'), '/sandbox/')
            || str_starts_with((string) $this->setting('CLIENT_ID'), 'yp_pk_test_');
    }

    protected function url(string $path): string
    {
        return rtrim((string) $this->setting('BASE_URL'), '/').'/'.ltrim($path, '/');
    }

    public function returnUrl(): string
    {
        $configured = (string) $this->setting('RETURN_URL');

        return $configured !== ''
            ? $configured
            : rtrim((string) config('app.url'), '/').'/payment/'.$this->slug().'/return';
    }

    /** The URL to register under Webhooks in the YagoutPay portal. */
    public function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/payment/'.$this->slug().'/callback';
    }

    /** One of the three return URLs, carrying our reference and the outcome. */
    protected function returnUrlFor(string $reference, string $outcome): string
    {
        $base = $this->returnUrl();

        return $base.(str_contains($base, '?') ? '&' : '?').http_build_query([
            'requestId' => $reference,
            'outcome' => $outcome,
        ]);
    }

    /** YagoutPay expire unpaid sessions after about ten minutes. */
    protected function sessionMinutes(): int
    {
        return max(1, (int) $this->setting('SESSION_MINUTES', '15'));
    }

    /** How long a failed or expired session can still turn into a success. */
    protected function lateSuccessHours(): int
    {
        return max(0, (int) $this->setting('LATE_SUCCESS_HOURS', '6'));
    }

    protected function http()
    {
        $request = Http::acceptJson()
            ->asJson()
            ->connectTimeout(15)
            ->timeout(max(5, (int) $this->setting('TIMEOUT_SECONDS', '30')));

        // Only for a test host whose certificate the server cannot validate.
        if (filter_var($this->setting('INSECURE_SKIP_TLS_VERIFY', 'false'), FILTER_VALIDATE_BOOL)) {
            $request = $request->withoutVerifying();
        }

        return $request;
    }

    // ---------------------------------------------------------------------
    // Access token
    // ---------------------------------------------------------------------

    /**
     * A Bearer token, cached until shortly before it expires.
     *
     * Token requests are rate limited per IP and per key, so one token is
     * shared by every request until it is close to expiry. The cache key
     * includes the client id, so switching from sandbox to live keys never
     * reuses a sandbox token.
     */
    public function accessToken(bool $fresh = false): string
    {
        $cacheKey = 'payments:yagoutpay:token:'.sha1((string) $this->setting('BASE_URL').'|'.(string) $this->setting('CLIENT_ID'));

        if (! $fresh && is_string($cached = Cache::get($cacheKey)) && $cached !== '') {
            return $cached;
        }

        $response = $this->http()->post($this->url('auth/token'), [
            'client_id' => (string) $this->setting('CLIENT_ID'),
            'client_secret' => (string) $this->setting('CLIENT_SECRET'),
        ]);

        $token = (string) ($response->json('access_token') ?? '');

        if (! $response->successful() || $token === '') {
            Log::error('YagoutPay refused the access token request', [
                'http' => $response->status(),
                'error' => $response->json('error'),
                'message' => $response->json('message'),
            ]);

            throw new \RuntimeException(
                'YagoutPay did not issue an access token ('.($response->json('error') ?? 'HTTP '.$response->status()).').'
            );
        }

        $ttl = max(60, (int) ($response->json('expires_in') ?? 3600) - 120);
        Cache::put($cacheKey, $token, $ttl);

        return $token;
    }

    /**
     * An authorised request. A 401 (token expired or revoked early) is retried
     * once with a fresh token.
     */
    protected function authorised(string $method, string $path, array $body = []): Response
    {
        $send = fn (string $token): Response => $method === 'GET'
            ? $this->http()->withToken($token)->get($this->url($path))
            : $this->http()->withToken($token)->post($this->url($path), $body);

        $response = $send($this->accessToken());

        if ($response->status() === 401) {
            $response = $send($this->accessToken(true));
        }

        return $response;
    }

    // ---------------------------------------------------------------------
    // Orders
    // ---------------------------------------------------------------------

    /**
     * Open a checkout session and return the page the member must open.
     *
     * Throws on any refusal. EqubOrderService turns that into a logged error
     * and a plain message for the member, and the pending rows are removed,
     * because nothing was charged.
     */
    public function createOrder(string $reference, float $amount, string $narration, ?string $customerPhone = null): array
    {
        $amount = round($amount, 2);
        $minor = (int) round($amount * 100);

        if ($amount < 1) {
            throw new \RuntimeException('YagoutPay needs an amount of at least 1 ETB.');
        }

        if (strlen($reference) > 128) {
            throw new \RuntimeException('Reference too long for YagoutPay (max 128).');
        }

        $existing = PaymentGatewayOrder::query()
            ->where('gateway', $this->slug())
            ->where('reference', $reference)
            ->first();

        // Re-presenting an order: hand back the page already issued for it
        // while the session is still young. YagoutPay would also return the
        // same open session for the same requestId.
        if ($existing && filled($existing->checkout_url)
            && (int) $existing->amount_minor === $minor
            && $existing->created_at?->gt(now()->subMinutes(9))) {
            return $this->payloadFor($existing);
        }

        $body = [
            'requestId' => $reference,
            'amount' => $amount,
            'description' => $this->narration($narration),
            'successUrl' => $this->returnUrlFor($reference, 'success'),
            'failUrl' => $this->returnUrlFor($reference, 'fail'),
            'cancelUrl' => $this->returnUrlFor($reference, 'cancel'),
        ];

        if (($phone = $this->normalisePhone($customerPhone)) !== null) {
            $body['customerPhone'] = $phone;
        }

        if (($pageId = (string) $this->setting('CHECKOUT_PAGE_ID')) !== '') {
            $body['checkoutPageId'] = $pageId;
        }

        try {
            $response = $this->authorised('POST', 'checkout/sessions', $body);
        } catch (\Throwable $e) {
            Log::error('YagoutPay session could not be created', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            throw new \RuntimeException('Could not reach YagoutPay to start this payment.');
        }

        $data = (array) ($response->json('data') ?? []);
        $sessionId = (string) ($data['sessionId'] ?? '');
        $checkoutUrl = (string) ($data['checkoutUrl'] ?? '');

        if (! $response->successful() || $sessionId === '' || ! str_starts_with($checkoutUrl, 'https://')) {
            Log::error('YagoutPay refused the checkout session', [
                'reference' => $reference,
                'http' => $response->status(),
                'body' => $response->json() ?? $response->body(),
            ]);

            throw new \RuntimeException(
                'YagoutPay did not accept the order ('.($response->json('error') ?? 'HTTP '.$response->status()).': '
                .($response->json('message') ?? 'no message').').'
            );
        }

        // YagoutPay hand back the EXISTING session for a requestId they have
        // seen before, whatever state it is in (checked in sandbox). A session
        // that has already ended cannot be paid again, so a member must not be
        // sent to it. A completed one is fine to open: the page shows it paid,
        // and the return makes us credit it.
        $sessionStatus = strtolower((string) ($data['status'] ?? 'open'));

        if (in_array($sessionStatus, ['expired', 'cancelled', 'failed'], true)) {
            Log::warning('YagoutPay returned an ended session for this reference', [
                'reference' => $reference,
                'status' => $sessionStatus,
            ]);

            throw new \RuntimeException('This payment session has already ended at YagoutPay ('.$sessionStatus.'). Please start a new payment.');
        }

        $order = PaymentGatewayOrder::updateOrCreate(
            ['gateway' => $this->slug(), 'reference' => $reference],
            [
                'external_order_id' => $sessionId,
                'checkout_url' => $checkoutUrl,
                'amount_minor' => $minor,
                'currency' => 'ETB',
                'status' => (string) ($data['status'] ?? 'open'),
                'register_response' => $this->withoutToken($data),
            ]
        );

        // A fresh session for an old row: start its clock again, so the
        // abandoned-session rule below measures this session and not the last.
        if (! $order->wasRecentlyCreated) {
            $order->forceFill(['created_at' => now()])->save();
        }

        Log::info('YagoutPay checkout session created', [
            'reference' => $reference,
            'session_id' => $sessionId,
            'amount' => $amount,
            'sandbox' => $this->isSandbox(),
        ]);

        return $this->payloadFor($order);
    }

    /**
     * What the app receives as `order_payload`: the same shape as EthSwitch,
     * so the phone's payment screen opens it with no change.
     */
    protected function payloadFor(PaymentGatewayOrder $order): array
    {
        return [
            'type' => 'web_checkout',
            'checkout_url' => $order->checkout_url,
            'gateway_order_id' => $order->external_order_id,
            'reference' => $order->reference,
            'return_url' => $this->returnUrl(),
            'amount' => number_format(((int) $order->amount_minor) / 100, 2, '.', ''),
            'currency' => 'ETB',
        ];
    }

    /** The checkout URL's ?t= token is a bearer secret for that page: not logged. */
    protected function withoutToken(array $data): array
    {
        // Responses also carry the page token on its own.
        unset($data['publicToken'], $data['methods']);

        if (isset($data['checkoutUrl'])) {
            $data['checkoutUrl'] = preg_replace('/([?&]t=)[^&]+/', '$1***', (string) $data['checkoutUrl']);
        }

        return $data;
    }

    protected function narration(?string $value): string
    {
        $clean = preg_replace('/[^\p{L}\p{N}\-_.#\/ ]+/u', ' ', (string) $value);
        $clean = trim((string) preg_replace('/\s+/', ' ', (string) $clean), ' .');

        return $clean === '' ? 'Equb contribution payment' : mb_substr($clean, 0, 200);
    }

    /** 09XXXXXXXX / 07XXXXXXXX, or null when it is not an Ethiopian mobile. */
    public function normalisePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if (preg_match('/^(?:251|0)?([79]\d{8})$/', (string) $digits, $m)) {
            return '0'.$m[1];
        }

        return null;
    }

    /** A hosted checkout needs no client credentials. */
    public function authPayload(?string $customerIdentifier = null): array
    {
        return [];
    }

    // ---------------------------------------------------------------------
    // Settlement
    // ---------------------------------------------------------------------

    /**
     * Ask YagoutPay whether this order was paid.
     *
     * @return array{success: bool, message?: string, data?: mixed, unconfigured?: bool, pending?: bool, not_found?: bool, answered?: bool, status?: mixed}
     */
    public function verifyPayment(string $reference): array
    {
        if (! $this->isConfigured()) {
            return [
                'success' => false,
                'unconfigured' => true,
                'message' => $this->displayName().' is not configured on this server.',
            ];
        }

        $order = PaymentGatewayOrder::query()
            ->where('gateway', $this->slug())
            ->where('reference', $reference)
            ->first();

        // We never opened a session for this reference, so no money can have
        // moved against it.
        if (! $order) {
            return [
                'success' => false,
                'pending' => true,
                'not_found' => true,
                'answered' => true,
                'message' => 'YagoutPay has no session for this reference.',
            ];
        }

        try {
            $response = $this->authorised('GET', 'checkout/sessions/by-request/'.rawurlencode($reference));
        } catch (\Throwable $e) {
            Log::error('YagoutPay status check could not be made', [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'pending' => true,
                'message' => 'Could not reach YagoutPay to verify this payment.',
            ];
        }

        $body = (array) ($response->json() ?? []);
        $session = $this->withoutToken((array) ($body['data'] ?? []));
        $status = strtolower(trim((string) ($session['status'] ?? '')));
        $data = ['session_id' => $order->external_order_id, 'response' => $session];

        $order->forceFill([
            'status' => $status === '' ? 'unknown' : $status,
            'last_checked_at' => now(),
            'status_response' => $response->successful() ? $session : $body,
        ])->save();

        $young = $order->created_at !== null
            && $order->created_at->gt(now()->subMinutes($this->sessionMinutes()));

        if ($response->status() === 404) {
            return [
                'success' => false,
                'pending' => true,
                'not_found' => ! $young,
                'answered' => true,
                'message' => 'YagoutPay has no record of this session.',
                'data' => $data,
            ];
        }

        // No status: bad keys, IP not allowed, an outage. Says nothing about
        // whether the member paid.
        if (! $response->successful() || $status === '') {
            Log::warning('YagoutPay status check was inconclusive; leaving pending', [
                'reference' => $reference,
                'http' => $response->status(),
                'error' => $body['error'] ?? null,
                'message' => $body['message'] ?? null,
            ]);

            return [
                'success' => false,
                'pending' => true,
                'message' => 'YagoutPay could not look this payment up right now.',
                'data' => $data,
            ];
        }

        if ($status === 'completed') {
            // Integrity before money: the session must be ours and for the
            // amount we asked. Anything else is logged and left for a person.
            $reportedRef = (string) ($session['requestId'] ?? '');
            $reportedAmount = $session['amount'] ?? null;

            $refMismatch = $reportedRef !== '' && $reportedRef !== $order->reference;
            $amountMismatch = is_numeric($reportedAmount)
                && (int) round(((float) $reportedAmount) * 100) !== (int) $order->amount_minor;
            $currencyMismatch = isset($session['currency']) && strtoupper((string) $session['currency']) !== 'ETB';

            if ($refMismatch || $amountMismatch || $currencyMismatch) {
                Log::critical('YagoutPay reports COMPLETED but the session does not match ours; NOT credited', [
                    'reference' => $reference,
                    'reported_request_id' => $reportedRef,
                    'reported_amount' => $reportedAmount,
                    'reported_currency' => $session['currency'] ?? null,
                    'registered_amount_minor' => $order->amount_minor,
                ]);

                return [
                    'success' => false,
                    'pending' => true,
                    'message' => 'YagoutPay reported this payment with details that do not match the order.',
                    'data' => $data,
                ];
            }

            Log::info('YagoutPay payment verified', [
                'reference' => $reference,
                'session_id' => $order->external_order_id,
                'method' => $session['paymentMethod'] ?? null,
                'sandbox' => $this->isSandbox(),
            ]);

            return ['success' => true, 'data' => $data, 'message' => 'Payment verified successfully'];
        }

        if ($status === 'cancelled') {
            return [
                'success' => false,
                'status' => $status,
                'message' => 'The payment was cancelled on the YagoutPay page.',
                'data' => $data,
            ];
        }

        if (in_array($status, ['failed', 'expired'], true)) {
            // Not final: YagoutPay keep checking a timed-out wallet for a few
            // hours and can still report success. Until then it stays pending,
            // but `answered` lets the member pay again a couple of minutes
            // later (EqubPaymentController::retryHold()).
            $stillWatching = $order->created_at !== null
                && $order->created_at->gt(now()->subHours($this->lateSuccessHours()));

            if ($stillWatching) {
                return [
                    'success' => false,
                    'pending' => true,
                    'answered' => true,
                    'status' => $status,
                    'message' => 'The payment did not complete. YagoutPay may still confirm it within a few hours.',
                    'data' => $data,
                ];
            }

            return [
                'success' => false,
                'status' => $status,
                'message' => $status === 'expired'
                    ? 'The YagoutPay session expired without payment.'
                    : 'The payment was not successful.',
                'data' => $data,
            ];
        }

        // open: the page was issued but nothing was paid. While young, the
        // member may still be on it; after that it is abandoned, and not_found
        // lets settlement retire it.
        if ($status === 'open') {
            return [
                'success' => false,
                'pending' => true,
                'not_found' => ! $young,
                'answered' => true,
                'status' => $status,
                'message' => $young
                    ? 'Waiting for the payment to be completed.'
                    : 'This payment was started but never completed.',
                'data' => $data,
            ];
        }

        // pending (wallet confirmation in progress) or anything new.
        if ($status !== 'pending') {
            Log::warning('YagoutPay returned an unknown status; leaving pending', [
                'reference' => $reference,
                'status' => $status,
            ]);
        }

        return [
            'success' => false,
            'pending' => true,
            'status' => $status,
            'message' => 'YagoutPay has not confirmed this payment yet.',
            'data' => $data,
        ];
    }

    public function extractSettlement(array $data): array
    {
        $session = (array) ($data['response'] ?? []);

        // "2026-12-18 10:06:50", no zone: YagoutPay's local time (EAT).
        $paidAt = $session['completedAt'] ?? null;

        try {
            $paidAt = is_string($paidAt) && $paidAt !== ''
                ? Carbon::parse($paidAt, (string) ($this->setting('TIMEZONE', 'Africa/Addis_Ababa') ?: 'Africa/Addis_Ababa'))
                : null;
        } catch (\Throwable) {
            $paidAt = null;
        }

        // gatewayTransactionId is the wallet's (Telebirr, CBE ...) own id: the
        // one to quote when matching a statement. paymentMethod says which.
        $method = $session['paymentMethod'] ?? null;
        $txn = $session['gatewayTransactionId'] ?? $session['gatewayOrderId'] ?? null;

        return array_filter([
            'transaction_id' => $data['session_id'] ?? ($session['sessionId'] ?? null),
            'bank_reference' => $txn !== null ? ($method ? $method.' '.$txn : $txn) : ($session['orderNumber'] ?? null),
            'paid_at' => $paidAt,
            'amount' => isset($session['amount']) && is_numeric($session['amount'])
                ? number_format((float) $session['amount'], 2, '.', '')
                : null,
            'payer_phone' => $session['customerPhone'] ?? null,
            'payload' => $data === [] ? null : $data,
        ], fn ($v) => $v !== null);
    }

    // ---------------------------------------------------------------------
    // Inbound
    // ---------------------------------------------------------------------

    /**
     * X-YagoutPay-Signature: t=<unix>,v1=<hex>, where
     * v1 = HMAC-SHA256(YAGOUTPAY_WEBHOOK_SECRET, "{t}.{rawBody}").
     *
     * Rejected when the secret is unset, the header is malformed, the time is
     * more than five minutes off, or the HMAC does not match. Even a valid
     * webhook settles nothing by itself: settlement still asks the status API.
     */
    public function verifyNotificationSignature(string $rawBody, ?string $signature): bool
    {
        $secret = (string) $this->setting('WEBHOOK_SECRET');

        if ($secret === '' || ! $signature) {
            return false;
        }

        if (! preg_match('/(?:^|,)\s*t=(\d+)\s*(?:,|$)/', $signature, $t)
            || ! preg_match('/(?:^|,)\s*v1=([a-f0-9]+)\s*(?:,|$)/i', $signature, $v1)) {
            return false;
        }

        if (abs(time() - (int) $t[1]) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $t[1].'.'.$rawBody, $secret);

        return hash_equals($expected, strtolower($v1[1]));
    }

    public function signatureHeaders(): array
    {
        return $this->config['signature_headers'] ?? ['x-yagoutpay-signature'];
    }

    public function extractReference(array $payload): ?string
    {
        return $this->referenceFromReturn($payload);
    }

    /**
     * Which of our references a returning browser or a webhook is about.
     *
     * The return URLs carry requestId; a webhook carries data.requestId and
     * data.sessionId. Accepted only if we actually opened that session.
     */
    public function referenceFromReturn(array $params): ?string
    {
        $candidates = [
            $params['requestId'] ?? null,
            data_get($params, 'data.requestId'),
        ];

        foreach ($candidates as $candidate) {
            $reference = trim((string) $candidate);

            if ($reference !== '' && strlen($reference) <= 128) {
                $known = PaymentGatewayOrder::query()
                    ->where('gateway', $this->slug())
                    ->where('reference', $reference)
                    ->exists();

                if ($known) {
                    return $reference;
                }
            }
        }

        $sessionId = trim((string) ($params['sessionId'] ?? data_get($params, 'data.sessionId') ?? ''));

        if ($sessionId !== '' && strlen($sessionId) <= 128) {
            $reference = PaymentGatewayOrder::query()
                ->where('gateway', $this->slug())
                ->where('external_order_id', $sessionId)
                ->value('reference');

            if ($reference) {
                return (string) $reference;
            }
        }

        return null;
    }

    public function exchangeCustomerIdentifier(string $identifier): array
    {
        return ['success' => false, 'unsupported' => true, 'message' => 'Not applicable to a hosted checkout.'];
    }

    public function clientConfig(): array
    {
        $client = $this->config['client'] ?? [];

        return [
            'slug' => $this->slug(),
            'name' => $this->displayName(),
            // Open order_payload.checkout_url, then poll the contribution.
            'kind' => $client['kind'] ?? 'web_checkout',
            'bridge' => null,
            'app_code' => null,
            'stage' => $this->isSandbox() ? 'sandbox' : 'live',
            'supports_identity' => false,
        ];
    }
}
