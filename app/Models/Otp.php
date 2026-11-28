<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A one-time code sent by SMS. See App\Services\Auth\OtpService.
 *
 * `code` holds a keyed hash of the code, never the code itself.
 * `code_encrypted` holds the code encrypted with APP_KEY, only so a failed
 * SMS can be sent again; it is cleared once the code is used or expires.
 */
class Otp extends Model
{
    public const DELIVERY_PENDING = 'pending';

    public const DELIVERY_SENT = 'sent';

    public const DELIVERY_RETRYING = 'retrying';

    public const DELIVERY_FAILED = 'failed';

    protected $fillable = [
        'phone',
        'code',
        'expires_at',
        'verified_at',
        'provider',
        'request_id',
        'attempts',
        'delivery_status',
        'delivery_attempts',
        'delivered_via',
        'last_delivery_at',
        'next_retry_at',
        'code_encrypted',
        'verification_token_hash',
        'consumed_at',
        'ip',
    ];

    protected $hidden = [
        'code',
        'code_encrypted',
        'verification_token_hash',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'verified_at' => 'datetime',
        'last_delivery_at' => 'datetime',
        'next_retry_at' => 'datetime',
        'consumed_at' => 'datetime',
        'attempts' => 'integer',
        'delivery_attempts' => 'integer',
    ];

    public function scopeValid($query)
    {
        return $query->where('expires_at', '>', now())
            ->whereNull('verified_at');
    }
}
