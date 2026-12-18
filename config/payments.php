<?php

use App\Services\Payments\Gateways\AwashGateway;
use App\Services\Payments\Gateways\CbeGateway;
use App\Services\Payments\Gateways\DashenGateway;
use App\Services\Payments\Gateways\HijraGateway;
use App\Services\Payments\Gateways\NpgGateway;
use App\Services\Payments\Gateways\YagoutPayGateway;

return [

    /*
    |--------------------------------------------------------------------------
    | Payment gateways
    |--------------------------------------------------------------------------
    |
    | Niya collects contributions through banks, and there will be several:
    | Dashen first, then CBE, Awash and the rest. This file is the register of
    | them. PaymentGatewayManager reads it; nothing else in the application
    | knows which banks exist.
    |
    | HOW TO ADD A BANK
    |
    |   1. Add a case to App\Enums\EqubPaymentMethod with the slug as its
    |      value. The slug is what lands in equb_payments.payment_method, so
    |      choose it once and never change it — historical rows carry it.
    |   2. Write the gateway class. If the bank uses the fabric scheme
    |      (timestamp / nonce_str / method / version / biz_content, RSA `sign`,
    |      HMAC `confirmpayload`) extend FabricGateway and you will mostly be
    |      declaring names. Otherwise implement PaymentGateway directly.
    |   3. Add a block below.
    |   4. Add the env keys. Every gateway reads its own config through its
    |      `env_prefix`, so DASHEN_APP_SECRET, CBE_APP_SECRET and so on never
    |      collide.
    |   5. Add a client bridge in the apps — see
    |      Mobile/lib/core/service/payments/payment_bridge.dart.
    |
    | Nothing else changes. Route registration, validation rules, the admin
    | filter, the settings screen and the API's provider list are all derived
    | from this array.
    |
    | A gateway that is registered but not fully configured is reported as
    | unavailable rather than offered and then failing at the moment someone
    | tries to pay — see PaymentGateway::isConfigured().
    |
    */

    'gateways' => [

        'dashen' => [
            'class' => DashenGateway::class,
            'name' => 'Dashen Bank',

            // Prefixes every env key this gateway reads: DASHEN_APP_SECRET,
            // DASHEN_MERCHANT_CODE, and so on.
            'env_prefix' => 'DASHEN',

            // Which client-side bridge authorises the payment. The apps look
            // this up to decide how to present the order; 'superapp' means the
            // order is handed to a host application over a JS bridge rather
            // than opened as a web checkout.
            'client' => [
                'kind' => 'superapp',
                // The global object the mini app talks to.
                'bridge' => 'dashenbanksuperapp',
            ],

            // Which apps offer this bank. 'miniapp' is the Niya mini app inside
            // the Dashen SuperApp, and every client that does not say which it
            // is (older mobile builds included), so their list never changes.
            'channels' => ['miniapp'],

            // Headers the bank may sign its settlement notification with. All
            // are tried; the first one present is checked. Listing more than
            // one costs nothing and saves an outage when a bank quietly
            // renames its header.
            'signature_headers' => [
                'x-dashen-signature',
                'x-api-signature',
                'x-signature',
            ],
        ],

        /*
        | EthSwitch National Payment Gateway (NPG): card payments.
        |
        | A hosted checkout, not a super-app: the member opens the card page
        | EthSwitch returns, and is sent back to /payment/npg/return. Settings
        | are NPG_BASE_URL, NPG_USERNAME, NPG_PASSWORD and friends, read from
        | the settings table first and .env second (EnvService). See NpgGateway.
        |
        | Offered to the mobile app only (`channels`): the mini app pays
        | inside the Dashen SuperApp and never sees it. Settled into the same
        | Dashen Bank account, with Dashen as EthSwitch acquirer.
        |
        | `listed_setting` is the off-switch. It is ON unless set to false:
        |   NPG_SHOW_IN_APPS=false    hidden from the phone app, which falls
        |                             back to the Dashen sheet (npg:test still
        |                             works)
        |   anything else, or unset   offered to the phone app
        */
        'npg' => [
            'class' => NpgGateway::class,
            'name' => 'EthSwitch Card',
            'env_prefix' => 'NPG',
            'client' => [
                'kind' => 'web_checkout',
            ],
            'channels' => ['mobile'],
            'listed_setting' => 'NPG_SHOW_IN_APPS',
            'signature_headers' => ['x-npg-signature'],
        ],

        /*
        | Hijra Bank: USSD push.
        |
        | Niya asks Hijra to push a USSD prompt to the payer's phone; the
        | member approves with their PIN; Hijra calls /payment/hijra/callback
        | and we confirm with GET /payments/{ref} before crediting. Settings:
        | HIJRA_TOKEN_URL, HIJRA_BASE_URL, HIJRA_CLIENT_ID, HIJRA_CLIENT_SECRET.
        |
        | Off in the apps until HIJRA_SHOW_IN_APPS is set to anything but
        | false: the apps need a "check your phone" screen first.
        */
        'hijra' => [
            'class' => HijraGateway::class,
            'name' => 'Hijra Bank',
            'env_prefix' => 'HIJRA',
            'client' => [
                'kind' => 'ussd_push',
            ],
            'channels' => ['mobile'],
            'listed_setting' => 'HIJRA_SHOW_IN_APPS',
            'signature_headers' => ['x-hijra-signature'],
        ],

        /*
        | Commercial Bank of Ethiopia: CBE Mobile Banking ("Unified Outgoing").
        |
        | Reversed direction: CBE calls US at /api/cbe/token, /api/cbe/Query and
        | /api/cbe/payment, through the IPSec tunnel, when a customer pays a
        | 10-digit Niya reference in CBE Mobile Banking. See CbeController.
        | Settings (settings table, set with `php artisan cbe:setup`):
        | CBE_CLIENT_ID, CBE_CLIENT_SECRET, CBE_CREDIT_ACCOUNT, CBE_TIN,
        | CBE_ALLOWED_IPS.
        |
        | Hidden from the apps until CBE_SHOW_IN_APPS=true: the apps need a
        | screen that shows the member their reference first.
        */
        'cbe' => [
            'class' => CbeGateway::class,
            'name' => 'CBE Mobile Banking',
            'env_prefix' => 'CBE',
            'client' => [
                'kind' => 'bill_reference',
            ],
            'channels' => ['mobile'],
            'listed_setting' => 'CBE_SHOW_IN_APPS',
            'signature_headers' => [],
        ],

        /*
        | Awash Bank: Merchant Customer Debit ("Jupiter"), through the IPSec VPN.
        |
        | Niya sends MerchantRS/DebitRequest with the payer's phone; the member
        | approves on their phone; Awash calls /payment/awash/callback and we
        | confirm with MerchantRS/DebitStatus before crediting. Same flow and
        | same app screen as Hijra (kind ussd_push). Settings: AWASH_BASE_URL,
        | AWASH_MERCHANT_CODE, AWASH_TILL_NUMBER, AWASH_PASSWORD (and
        | AWASH_RESOLVE_IP / AWASH_SOURCE_IP for the tunnel). See AwashGateway
        | and Awash/AWASH_INTEGRATION.md.
        |
        | Hidden from the apps while AWASH_SHOW_IN_APPS=off; awash:test
        | still works.
        */
        'awash' => [
            'class' => AwashGateway::class,
            'name' => 'Awash Bank',
            'env_prefix' => 'AWASH',
            'client' => [
                'kind' => 'ussd_push',
            ],
            'channels' => ['mobile'],
            'listed_setting' => 'AWASH_SHOW_IN_APPS',
            'signature_headers' => ['x-awash-signature'],
        ],

        /*
        | YagoutPay: hosted checkout (Telebirr, CBE MB, Awash and more).
        |
        | Same flow as EthSwitch (kind web_checkout), so the phone app opens it
        | in the same in-app payment screen with no new release: we create a
        | checkout session, the member pays on YagoutPay's page, is sent back
        | to /payment/yagoutpay/return, and we confirm with the status API
        | before crediting. Settings: YAGOUTPAY_BASE_URL (sandbox or live),
        | YAGOUTPAY_CLIENT_ID, YAGOUTPAY_CLIENT_SECRET, optional
        | YAGOUTPAY_WEBHOOK_SECRET. See YagoutPayGateway and
        | YagoutPay/YAGOUTPAY_INTEGRATION.md.
        |
        | Hidden from the apps while YAGOUTPAY_SHOW_IN_APPS=off;
        | yagoutpay:test still works.
        */
        'yagoutpay' => [
            'class' => YagoutPayGateway::class,
            'name' => 'YagoutPay',
            'env_prefix' => 'YAGOUTPAY',
            'client' => [
                'kind' => 'web_checkout',
            ],
            'channels' => ['mobile'],
            'listed_setting' => 'YAGOUTPAY_SHOW_IN_APPS',
            'signature_headers' => ['x-yagoutpay-signature'],
        ],

        /*
        | Coming next. Left here as a worked example rather than as dead
        | config: this is the whole diff for a bank on the fabric scheme, and
        | it is commented out only because the gateway class and credentials
        | do not exist yet. Uncommenting it without step 1 and step 2 above
        | will fail loudly at boot, which is the intended behaviour.
        |
        | 'cbe' => [
        |     'class' => CbeGateway::class,
        |     'name' => 'Commercial Bank of Ethiopia',
        |     'env_prefix' => 'CBE',
        |     'client' => ['kind' => 'superapp', 'bridge' => 'cbebirrsuperapp'],
        |     'signature_headers' => ['x-cbe-signature'],
        | ],
        |
        | 'awash' => [
        |     'class' => AwashGateway::class,
        |     'name' => 'Awash Bank',
        |     'env_prefix' => 'AWASH',
        |     'client' => ['kind' => 'superapp', 'bridge' => 'awashsuperapp'],
        |     'signature_headers' => ['x-awash-signature'],
        | ],
        */

    ],

    /*
    |--------------------------------------------------------------------------
    | Default gateway
    |--------------------------------------------------------------------------
    |
    | Used when a client creates a contribution without naming a provider.
    | Every current client names one, so this is a compatibility floor rather
    | than a routing decision.
    |
    */

    'default' => env('PAYMENTS_DEFAULT_GATEWAY', 'dashen'),

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | Ethiopian Birr throughout. There is no multi-currency settlement, and
    | amounts are decimal(12,2) end to end — never binary floats, which drift
    | at the cent level across a settlement window.
    |
    */

    'currency' => 'ETB',

];
