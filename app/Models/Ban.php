<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One ban. Never overwritten: lifting a ban fills lifted_at, so the history
 * of every ban — who, why, by whom, for how long, who lifted it and why —
 * stays readable.
 *
 * A ban is IN FORCE while lifted_at is null and banned_until is null
 * (permanent) or still in the future (temporary). A banned person:
 *
 *   - cannot sign in to the app or mini app (AuthService::login)
 *   - is signed out on their next request (JWTMiddleware)
 *   - cannot register again with the same phone (AuthService::register)
 *   - cannot reach the admin website, if it is a staff account
 *     (User::canAccessPanel)
 *
 * Their Equb places, payments and history are left exactly as they are: a
 * ban stops access, it does not touch money.
 */
class Ban extends Model
{
    public const CATEGORIES = [
        'fraud' => 'Fraud / fake payment',
        'non_payment' => 'Repeated non-payment',
        'abuse' => 'Abuse or harassment',
        'duplicate' => 'Duplicate / fake account',
        'security' => 'Security risk',
        'request' => 'At the member\'s own request',
        'other' => 'Other',
    ];

    protected $fillable = [
        'user_id',
        'phone',
        'name',
        'type',
        'category',
        'reason',
        'banned_until',
        'banned_by',
        'lifted_at',
        'lifted_by',
        'lift_reason',
    ];

    protected function casts(): array
    {
        return [
            'banned_until' => 'datetime',
            'lifted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Ban $ban): void {
            // Fill the phone and name from the account, so the ban still
            // stands if the account is deleted and the number registers again.
            if ($ban->user_id && (blank($ban->phone) || blank($ban->name))) {
                $user = User::find($ban->user_id);
                $ban->phone = $ban->phone ?: $user?->phone;
                $ban->name = $ban->name ?: ($user?->member?->full_name ?: $user?->name);
            }

            $ban->type = $ban->banned_until ? 'temporary' : 'permanent';
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'banned_by');
    }

    public function liftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lifted_by');
    }

    public function scopeInForce(Builder $query): Builder
    {
        return $query->whereNull('lifted_at')
            ->where(fn (Builder $q) => $q->whereNull('banned_until')->orWhere('banned_until', '>', now()));
    }

    public function isInForce(): bool
    {
        return $this->lifted_at === null && ($this->banned_until === null || $this->banned_until->isFuture());
    }

    /** 'active', 'expired' or 'lifted'. */
    public function state(): string
    {
        return match (true) {
            $this->lifted_at !== null => 'lifted',
            $this->banned_until !== null && $this->banned_until->isPast() => 'expired',
            default => 'active',
        };
    }

    /** The last nine digits: 0911..., 251911... and +251911... all match. */
    public static function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return strlen($digits) >= 9 ? substr($digits, -9) : null;
    }

    /** The ban in force for this account or this phone number, if any. */
    public static function activeFor(?User $user = null, ?string $phone = null): ?self
    {
        $key = static::phoneKey($phone ?? $user?->phone);

        if (! $user && ! $key) {
            return null;
        }

        try {
            return static::query()
                ->inForce()
                ->where(function (Builder $q) use ($user, $key) {
                    if ($user) {
                        $q->orWhere('user_id', $user->id);
                    }
                    if ($key) {
                        $q->orWhere('phone', 'like', '%'.$key);
                    }
                })
                ->latest('id')
                ->first();
        } catch (\Throwable) {
            // Table not migrated yet: nobody is banned.
            return null;
        }
    }

    /** What the person is told. Never names who banned them. */
    public function publicMessage(): string
    {
        $until = $this->banned_until
            ? ' until '.$this->banned_until->timezone(config('app.timezone'))->format('M j, Y H:i')
            : '';

        return 'Your account has been suspended'.$until.'. Reason: '.$this->reason
            .' If you think this is a mistake, please contact Niya support.';
    }

    /** The JSON error the API returns for a banned account. */
    public function toApiError(): array
    {
        return [
            'status' => 'error',
            'code' => 'account_banned',
            'message' => $this->publicMessage(),
            'banned_until' => $this->banned_until?->toIso8601String(),
        ];
    }
}
