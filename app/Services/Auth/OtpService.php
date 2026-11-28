<?php

namespace App\Services\Auth;

use App\Models\Otp;
use App\Services\SmsService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * One-time codes: getting them to the member fast, and keeping attackers out.
 *
 * DELIVERY
 *   Our server makes the code and sends it as a plain SMS, so any provider
 *   can carry it. Each tap of "send" tries up to 3 times straight away,
 *   switching between providers (the one in the settings first, then the
 *   other), with a short timeout on each. When GeezSMS says "Ethio Telecom
 *   service is temporarily unavailable", the next try goes out through
 *   AfroMessage a second later. If all 3 fail, the code is not lost: the
 *   `otp:retry-deliveries` job keeps trying every minute (6 tries in all)
 *   while the code is still valid.
 *
 * SECURITY
 *   - Codes come from a secure random source and are stored only as a keyed
 *     hash (plus an encrypted copy for re-sending). They never appear in logs.
 *   - A code dies after 5 wrong guesses, and expires after OTP_TTL_MINUTES.
 *   - Too many wrong guesses for one phone locks verification for 15 minutes.
 *   - Sends are limited: one every 30 seconds per phone, 5 per 15 minutes,
 *     15 per day, and a generous cap per network address.
 *   - A correct code produces a single-use proof, valid 30 minutes, that
 *     register, reset-password and delete-account-by-phone now require. None
 *     of those can be done for a phone without its code any more.
 */
class OtpService
{
    public const CODE_LENGTH = 4;

    /** Tries made while the member waits after tapping "send". */
    public const IMMEDIATE_TRIES = 3;

    /** Tries in all, the background retries included. */
    public const MAX_DELIVERY_TRIES = 6;

    public const MAX_WRONG_GUESSES = 5;

    public const RESEND_COOLDOWN_SECONDS = 30;

    public const PROOF_MINUTES = 30;

    public function __construct(
        protected SmsService $sms,
    ) {}

    /**
     * Make a code and get it to the phone.
     *
     * @return array{status: string, message: string, verificationId?: string, retry_after?: int, delivery?: string, http?: int}
     */
    public function send(string $phone, ?string $ip = null): array
    {
        $phone = static::normalizePhone($phone);

        if ($this->sms->configuredProviders() === []) {
            Log::critical('OTP requested but no SMS provider is configured.');

            return ['status' => 'error', 'message' => 'SMS is not available right now. Please try again later.', 'http' => 503];
        }

        if ($limited = $this->sendLimit($phone, $ip)) {
            return $limited;
        }

        $code = str_pad((string) random_int(0, (10 ** self::CODE_LENGTH) - 1), self::CODE_LENGTH, '0', STR_PAD_LEFT);
        $requestId = Str::random(40);
        $ttl = max(2, (int) app(\App\Services\EnvService::class)->get('OTP_TTL_MINUTES', '5'));

        $otp = DB::transaction(function () use ($phone, $code, $requestId, $ttl, $ip) {
            // Only the newest code works: earlier ones for this phone expire now.
            Otp::where('phone', $phone)
                ->whereNull('verified_at')
                ->where('expires_at', '>', now())
                ->update(['expires_at' => now(), 'code_encrypted' => null]);

            return Otp::create([
                'phone' => $phone,
                'code' => static::hashCode($phone, $code),
                'code_encrypted' => Crypt::encryptString($code),
                'request_id' => $requestId,
                'expires_at' => now()->addMinutes($ttl),
                'provider' => 'local',
                'delivery_status' => Otp::DELIVERY_PENDING,
                'ip' => $ip,
            ]);
        });

        $this->hit($phone, $ip);

        $delivered = $this->deliver($otp, $code, self::IMMEDIATE_TRIES);

        if ($delivered) {
            return [
                'status' => 'success',
                'message' => 'OTP sent successfully',
                'verificationId' => $requestId,
                'retry_after' => self::RESEND_COOLDOWN_SECONDS,
                'delivery' => 'sent',
            ];
        }

        // Every provider failed just now. The code stays valid and the
        // background job keeps trying; the member can still tap resend.
        $otp->forceFill([
            'delivery_status' => Otp::DELIVERY_RETRYING,
            'next_retry_at' => now()->addSeconds(20),
        ])->save();

        return [
            'status' => 'success',
            'message' => 'The SMS network is slow right now. Your code is on its way — if it has not arrived in a minute, tap resend.',
            'verificationId' => $requestId,
            'retry_after' => self::RESEND_COOLDOWN_SECONDS,
            'delivery' => 'retrying',
        ];
    }

    /**
     * Check a code.
     *
     * @return array{status: string, message: string, verificationToken?: string, http?: int}
     */
    public function verify(string $phone, ?string $requestId, string $code, ?string $ip = null): array
    {
        $phone = static::normalizePhone($phone);
        $phoneKey = 'otp-verify:phone:'.sha1($phone);
        $ipKey = 'otp-verify:ip:'.($ip ?? 'none');

        if (RateLimiter::tooManyAttempts($phoneKey, 10) || RateLimiter::tooManyAttempts($ipKey, 100)) {
            $wait = max(RateLimiter::availableIn($phoneKey), RateLimiter::availableIn($ipKey));

            return [
                'status' => 'error',
                'message' => 'Too many wrong codes. Please wait '.static::minutes($wait).' and request a new code.',
                'http' => 429,
            ];
        }

        /** @var Otp|null $otp */
        $otp = Otp::where('phone', $phone)->valid()->latest('id')->first();

        $requestMatches = $otp && (
            ! $otp->request_id
            || ($requestId !== null && hash_equals((string) $otp->request_id, (string) $requestId))
        );

        if (! $otp || ! $requestMatches) {
            RateLimiter::hit($phoneKey, 900);
            RateLimiter::hit($ipKey, 900);

            return ['status' => 'error', 'message' => 'Invalid or expired code. Please request a new one.'];
        }

        if ($otp->attempts >= self::MAX_WRONG_GUESSES) {
            $otp->forceFill(['expires_at' => now(), 'code_encrypted' => null])->save();

            return ['status' => 'error', 'message' => 'Too many wrong codes. Please request a new code.'];
        }

        if (! hash_equals((string) $otp->code, static::hashCode($phone, trim($code)))) {
            $otp->increment('attempts');
            RateLimiter::hit($phoneKey, 900);
            RateLimiter::hit($ipKey, 900);

            $left = self::MAX_WRONG_GUESSES - $otp->attempts;

            if ($left <= 0) {
                $otp->forceFill(['expires_at' => now(), 'code_encrypted' => null])->save();

                return ['status' => 'error', 'message' => 'Too many wrong codes. Please request a new code.'];
            }

            return ['status' => 'error', 'message' => "Wrong code. {$left} attempt(s) left."];
        }

        $token = Str::random(64);

        $otp->forceFill([
            'verified_at' => now(),
            'code_encrypted' => null,
            'verification_token_hash' => hash('sha256', $token),
            'delivery_status' => Otp::DELIVERY_SENT,
        ])->save();

        RateLimiter::clear($phoneKey);

        return [
            'status' => 'success',
            'message' => 'OTP verified successfully',
            'verificationToken' => $token,
        ];
    }

    /**
     * Whether this phone passed a code check in the last 30 minutes and that
     * proof has not been used yet. With a token, it must be that proof's token.
     */
    public function hasProof(string $phone, ?string $token = null): bool
    {
        return $this->proof(static::normalizePhone($phone), $token) !== null;
    }

    /** Use up the proof, so it cannot be replayed. */
    public function consumeProof(string $phone, ?string $token = null): bool
    {
        $otp = $this->proof(static::normalizePhone($phone), $token);

        if (! $otp) {
            return false;
        }

        return Otp::whereKey($otp->id)->whereNull('consumed_at')->update(['consumed_at' => now()]) === 1;
    }

    /**
     * Re-send codes that have not got through yet. Run every minute by the
     * scheduler (`otp:retry-deliveries`).
     *
     * @return array{tried: int, delivered: int, gave_up: int}
     */
    public function retryPending(): array
    {
        $tried = $delivered = $gaveUp = 0;

        $pending = Otp::query()
            ->whereIn('delivery_status', [Otp::DELIVERY_RETRYING, Otp::DELIVERY_PENDING])
            ->whereNull('verified_at')
            ->whereNotNull('code_encrypted')
            ->where('expires_at', '>', now()->addSeconds(45))
            ->where(fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
            ->where('created_at', '<=', now()->subSeconds(15))
            ->orderBy('id')
            ->limit(50)
            ->get();

        foreach ($pending as $otp) {
            $tried++;

            try {
                $code = Crypt::decryptString($otp->code_encrypted);
            } catch (\Throwable) {
                $otp->forceFill(['delivery_status' => Otp::DELIVERY_FAILED, 'code_encrypted' => null])->save();
                $gaveUp++;

                continue;
            }

            if ($this->deliver($otp, $code, 2)) {
                $delivered++;

                continue;
            }

            if ($otp->delivery_attempts >= self::MAX_DELIVERY_TRIES) {
                $otp->forceFill(['delivery_status' => Otp::DELIVERY_FAILED])->save();
                $gaveUp++;
                Log::warning('OTP could not be delivered after every retry.', ['otp_id' => $otp->id]);
            } else {
                $otp->forceFill([
                    'delivery_status' => Otp::DELIVERY_RETRYING,
                    'next_retry_at' => now()->addSeconds(40),
                ])->save();
            }
        }

        return ['tried' => $tried, 'delivered' => $delivered, 'gave_up' => $gaveUp];
    }

    // ------------------------------------------------------------------

    /**
     * Try to send, switching providers between tries. True once one gets
     * through.
     */
    protected function deliver(Otp $otp, string $code, int $tries): bool
    {
        $providers = $this->sms->configuredProviders();

        if ($providers === []) {
            return false;
        }

        $message = "Niya Ekub: {$code} is your verification code. It expires in "
            .max(1, (int) now()->diffInMinutes($otp->expires_at, true))
            .' minutes. Never share it with anyone, not even Niya staff.';

        // Start on the provider that did NOT fail last time.
        $offset = (int) $otp->delivery_attempts;

        for ($i = 0; $i < $tries; $i++) {
            if ($otp->delivery_attempts >= self::MAX_DELIVERY_TRIES) {
                return false;
            }

            $provider = $providers[($offset + $i) % count($providers)];
            $result = $this->sms->sendOtpMessage($provider, $otp->phone, $message, 8);

            $otp->forceFill([
                'delivery_attempts' => $otp->delivery_attempts + 1,
                'last_delivery_at' => now(),
            ]);

            if ($result['ok']) {
                $otp->forceFill([
                    'delivery_status' => Otp::DELIVERY_SENT,
                    'delivered_via' => $provider,
                    'next_retry_at' => null,
                ])->save();

                return true;
            }

            $otp->save();

            Log::warning('OTP send failed, trying again.', [
                'otp_id' => $otp->id,
                'provider' => $provider,
                'try' => $otp->delivery_attempts,
                'reason' => $result['message'],
            ]);

            // Brief pause before the next try; a different provider needs none.
            if ($i < $tries - 1 && count($providers) === 1) {
                usleep(700_000);
            }
        }

        return false;
    }

    /** @return array{status: string, message: string, retry_after: int, http: int}|null */
    protected function sendLimit(string $phone, ?string $ip): ?array
    {
        $lastRaw = Otp::where('phone', $phone)->latest('id')->value('created_at');
        $last = $lastRaw ? \Illuminate\Support\Carbon::parse($lastRaw) : null;

        if ($last && now()->diffInSeconds($last, true) < self::RESEND_COOLDOWN_SECONDS) {
            $wait = self::RESEND_COOLDOWN_SECONDS - (int) now()->diffInSeconds($last, true);

            return [
                'status' => 'error',
                'message' => "Please wait {$wait} seconds before requesting another code.",
                'retry_after' => $wait,
                'http' => 429,
            ];
        }

        $phoneHash = sha1($phone);

        foreach ([
            ['otp-send:phone:'.$phoneHash, 5, 'Too many codes requested. Please try again in :time.'],
            ['otp-send-day:phone:'.$phoneHash, 15, 'Too many codes requested today. Please try again in :time.'],
            ['otp-send:ip:'.($ip ?? 'none'), 60, 'Too many requests from your network. Please try again in :time.'],
        ] as [$key, $max, $text]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = RateLimiter::availableIn($key);

                return [
                    'status' => 'error',
                    'message' => str_replace(':time', static::minutes($wait), $text),
                    'retry_after' => $wait,
                    'http' => 429,
                ];
            }
        }

        return null;
    }

    protected function hit(string $phone, ?string $ip): void
    {
        $phoneHash = sha1($phone);
        RateLimiter::hit('otp-send:phone:'.$phoneHash, 900);
        RateLimiter::hit('otp-send-day:phone:'.$phoneHash, 86400);
        RateLimiter::hit('otp-send:ip:'.($ip ?? 'none'), 3600);
    }

    protected function proof(string $phone, ?string $token): ?Otp
    {
        $query = Otp::where('phone', $phone)
            ->whereNotNull('verified_at')
            ->whereNull('consumed_at')
            ->whereNotNull('verification_token_hash')
            ->where('verified_at', '>=', now()->subMinutes(self::PROOF_MINUTES))
            ->latest('id');

        if ($token !== null && $token !== '') {
            $query->where('verification_token_hash', hash('sha256', $token));
        }

        return $query->first();
    }

    public static function hashCode(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$code, (string) config('app.key'));
    }

    /** +2519XXXXXXXX, the way every auth request already formats it. */
    public static function normalizePhone(string $number): string
    {
        $number = ltrim(preg_replace('/\D/', '', $number) ?? '', '0');

        if (! str_starts_with($number, '251')) {
            $number = '251'.$number;
        }

        return '+'.$number;
    }

    protected static function minutes(int $seconds): string
    {
        return $seconds < 90 ? max(1, $seconds).' seconds' : (int) ceil($seconds / 60).' minutes';
    }
}
