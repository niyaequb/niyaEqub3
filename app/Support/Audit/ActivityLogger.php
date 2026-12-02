<?php

namespace App\Support\Audit;

use App\Models\AdminActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The back-office audit trail: who did what, to which record, when, from where.
 *
 * WHAT IS RECORDED AUTOMATICALLY
 *
 * Every create, update and delete of any model made by a signed-in admin or
 * staff user through the admin website (see register()), plus sign-in,
 * sign-out and failed sign-ins on the admin login. Changes are stored as
 * old → new values per field.
 *
 * Some changes are promoted to their own action so they can be found at once:
 *
 *   approved   a payment, leave request, agent payout request... moved to
 *              paid / approved (the "who approved this money" question)
 *   rejected   the same moved to failed / rejected
 *   feedback   a call-center log written (who gave feedback, and what)
 *   banned / unbanned   see App\Models\Ban
 *
 * WHAT IS NOT
 *
 * Anything done by the mobile app, the mini app, the agent app or the
 * scheduler. This is the record of the back office, by request: members'
 * own actions already have their own records (payments, join log, OTPs).
 *
 * Never throws. An audit write that fails is reported to the log and the
 * request carries on: losing one audit line is better than refusing to save
 * the payment it describes.
 */
class ActivityLogger
{
    /** Models never logged: logs themselves, and high-volume plumbing. */
    protected const IGNORED = [
        AdminActivityLog::class,
        \App\Models\EqubJoinLog::class,
        \App\Models\SmsLog::class,
        \App\Models\Otp::class,
    ];

    /** Fields never written to the log, or only as "changed". */
    protected const MASKED = ['password', 'remember_token', 'fcm_token', 'verification_token', 'secret', 'api_key', 'token'];

    /** Fields whose change alone is not worth a line. */
    protected const NOISE = ['updated_at', 'created_at', 'last_login_at', 'remember_token', 'last_overdue_notified_at'];

    protected static int $muted = 0;

    /** Run [$callback] without automatic model logging. */
    public static function quietly(callable $callback): mixed
    {
        static::$muted++;

        try {
            return $callback();
        } finally {
            static::$muted--;
        }
    }

    /**
     * Hook into every model event. Called once from AppServiceProvider.
     */
    public static function register(): void
    {
        \Illuminate\Support\Facades\Event::listen('eloquent.created: *', function (string $event, array $data): void {
            static::fromModelEvent('created', $data[0] ?? null);
        });

        \Illuminate\Support\Facades\Event::listen('eloquent.updated: *', function (string $event, array $data): void {
            static::fromModelEvent('updated', $data[0] ?? null);
        });

        \Illuminate\Support\Facades\Event::listen('eloquent.deleted: *', function (string $event, array $data): void {
            static::fromModelEvent('deleted', $data[0] ?? null);
        });

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($e): void {
            if (($e->guard ?? null) === 'web' && static::isBackOfficeUser($e->user)) {
                app(static::class)->log('login', 'auth.login', $e->user, 'Signed in to the admin website', user: $e->user);
            }
        });

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class, function ($e): void {
            if (($e->guard ?? null) === 'web' && $e->user && static::isBackOfficeUser($e->user)) {
                app(static::class)->log('logout', 'auth.logout', $e->user, 'Signed out', user: $e->user);
            }
        });

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Failed::class, function ($e): void {
            if (($e->guard ?? null) !== 'web' || ! static::isAdminRequest()) {
                return;
            }
            $who = $e->credentials['email'] ?? $e->credentials['phone'] ?? 'unknown';
            app(static::class)->log('login_failed', 'auth.failed', $e->user, 'Failed sign-in for '.$who, user: $e->user, force: true);
        });
    }

    protected static function isBackOfficeUser($user): bool
    {
        return $user instanceof \App\Models\User && ($user->isAdmin() || $user->isStaff());
    }

    /** A web (panel) request rather than the API or the console. */
    protected static function isAdminRequest(): bool
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return false;
        }

        $request = request();

        return $request !== null && ! $request->is('api/*');
    }

    protected static function fromModelEvent(string $action, $model): void
    {
        if (static::$muted > 0 || ! $model instanceof Model) {
            return;
        }

        foreach (static::IGNORED as $ignored) {
            if ($model instanceof $ignored) {
                return;
            }
        }

        if (! static::isAdminRequest()) {
            return;
        }

        $user = Auth::guard('web')->user();
        if (! static::isBackOfficeUser($user)) {
            return;
        }

        $changes = null;
        $event = Str::snake(class_basename($model)).'.'.$action;
        $amount = null;
        $description = null;

        if ($action === 'updated') {
            $changes = static::diff($model);
            if ($changes === []) {
                return;
            }

            // Promote status moves to approved / rejected.
            if (isset($changes['status'])) {
                $new = strtolower((string) $changes['status']['new']);
                if (in_array($new, ['paid', 'approved', 'completed', 'accepted', 'confirmed'], true)) {
                    $action = 'approved';
                } elseif (in_array($new, ['failed', 'rejected', 'declined', 'cancelled'], true)) {
                    $action = 'rejected';
                }
                $event = Str::snake(class_basename($model)).'.'.$action;
                $description = sprintf(
                    '%s %s: status %s → %s',
                    ucfirst($action === 'updated' ? 'changed' : $action),
                    static::label($model),
                    $changes['status']['old'] ?? '—',
                    $changes['status']['new'] ?? '—'
                );
            }
        } elseif ($action === 'created') {
            $changes = ['attributes' => static::clean($model->getAttributes())];
        } else {
            $changes = ['attributes' => static::clean($model->getOriginal())];
        }

        if ($model instanceof \App\Models\Ban) {
            if ($action === 'created') {
                $action = 'banned';
                $event = 'ban.created';
                $description = sprintf(
                    'Banned %s (%s) %s. Reason: %s',
                    $model->name ?: 'user #'.$model->user_id,
                    $model->phone ?: '—',
                    $model->banned_until ? 'until '.$model->banned_until->format('M j, Y H:i') : 'permanently',
                    $model->reason
                );
            } elseif ($action === 'updated' && isset($changes['lifted_at']) && $model->lifted_at) {
                $action = 'unbanned';
                $event = 'ban.lifted';
                $description = sprintf('Lifted the ban on %s (%s). Reason: %s', $model->name ?: 'user #'.$model->user_id, $model->phone ?: '—', $model->lift_reason ?: '—');
            }
        }

        if ($model instanceof \App\Models\CallCenterLog && $action === 'created') {
            $action = 'feedback';
            $event = 'call_center.feedback';
        }

        if ($model instanceof \App\Models\EqubPayment) {
            $amount = (float) $model->amount;
        } elseif (isset($model->amount) && is_numeric($model->amount)) {
            $amount = (float) $model->amount;
        }

        app(static::class)->log(
            action: $action,
            event: $event,
            subject: $model,
            description: $description ?? sprintf('%s %s', ucfirst($action), static::label($model)),
            changes: $changes,
            amount: $amount,
            user: $user,
        );
    }

    /**
     * Write one line. Usable directly for things that are not a model save
     * (an export, a top-up summary, a ban decision).
     */
    public function log(
        string $action,
        ?string $event = null,
        ?Model $subject = null,
        ?string $description = null,
        ?array $changes = null,
        ?float $amount = null,
        $user = null,
        bool $force = false,
    ): ?AdminActivityLog {
        try {
            $user ??= Auth::guard('web')->user();

            if (! $force && ! static::isBackOfficeUser($user)) {
                return null;
            }

            $request = app()->runningInConsole() ? null : request();

            $role = null;
            if ($user instanceof \App\Models\User) {
                $role = method_exists($user, 'getRoleNames') ? $user->getRoleNames()->implode(', ') : null;
                $role = $role ?: ucfirst((string) $user->type);
            }

            return static::quietly(fn () => AdminActivityLog::create([
                'user_id' => $user?->id,
                'user_name' => $user?->name,
                'user_phone' => $user?->phone,
                'role' => $role,
                'action' => $action,
                'event' => $event,
                'subject_type' => $subject ? $subject::class : null,
                'subject_id' => $subject?->getKey(),
                'subject_label' => $subject ? Str::limit(static::label($subject), 250) : null,
                'description' => $description ? Str::limit($description, 5000) : null,
                'changes' => $changes,
                'amount' => $amount,
                'ip' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 250, '') : null,
                'url' => $request ? Str::limit(static::pageUrl($request), 495, '') : null,
                'method' => $request?->method(),
                'created_at' => now(),
            ]));
        } catch (\Throwable $e) {
            Log::warning('Activity log write failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * The page the user was on. Livewire saves post to /livewire/update, which
     * says nothing; the Referer is the admin page they clicked on.
     */
    protected static function pageUrl($request): string
    {
        $url = $request->fullUrl();

        if (str_contains($url, '/livewire') && $request->headers->get('referer')) {
            return (string) $request->headers->get('referer');
        }

        return $url;
    }

    /** A human name for a record. */
    public static function label(Model $model): string
    {
        try {
            if ($model instanceof \App\Models\EqubPayment) {
                return sprintf(
                    'Payment #%d · %s ETB · %s',
                    $model->id,
                    number_format((float) $model->amount, 2),
                    $model->membership?->displayName() ?? 'membership #'.$model->equb_membership_id
                );
            }

            if ($model instanceof \App\Models\EqubMembership) {
                return $model->displayName().' in '.($model->equbGroup?->name ?? 'Equb #'.$model->equb_group_id);
            }

            if ($model instanceof \App\Models\Member) {
                return ($model->full_name ?: 'Member').' #'.$model->id;
            }
        } catch (\Throwable) {
            // fall through to the generic label
        }

        foreach (['name', 'full_name', 'title', 'label', 'reference', 'ref_no', 'phone'] as $field) {
            $value = $model->getAttribute($field);
            if (is_scalar($value) && filled($value)) {
                return class_basename($model).' "'.$value.'" #'.$model->getKey();
            }
        }

        return class_basename($model).' #'.$model->getKey();
    }

    /** @return array<string, array{old:mixed,new:mixed}> */
    protected static function diff(Model $model): array
    {
        $out = [];

        foreach ($model->getChanges() as $key => $new) {
            if (in_array($key, static::NOISE, true)) {
                continue;
            }

            $old = $model->getOriginal($key);
            $masked = static::isMasked($key);

            $out[$key] = [
                'old' => $masked ? '••••' : static::scalar($old),
                'new' => $masked ? '•••• (changed)' : static::scalar($new),
            ];
        }

        return $out;
    }

    protected static function clean(array $attributes): array
    {
        $out = [];

        foreach ($attributes as $key => $value) {
            if (in_array($key, ['created_at', 'updated_at'], true)) {
                continue;
            }
            $out[$key] = static::isMasked($key) ? '••••' : static::scalar($value);
        }

        return $out;
    }

    protected static function isMasked(string $key): bool
    {
        foreach (static::MASKED as $needle) {
            if (str_contains(strtolower($key), $needle)) {
                return true;
            }
        }

        return false;
    }

    protected static function scalar($value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_array($value) || is_object($value)) {
            return Str::limit(json_encode($value), 500);
        }
        if (is_string($value)) {
            return Str::limit($value, 500);
        }

        return $value;
    }
}
