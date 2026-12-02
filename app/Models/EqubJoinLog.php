<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One person joining one Equb. Written once, by EqubMembershipObserver, and
 * never changed afterwards. See the migration for why the details are copied
 * in rather than referenced.
 */
class EqubJoinLog extends Model
{
    public const SOURCES = [
        'mobile_app' => 'Mobile app',
        'mini_app' => 'Mini app (Dashen)',
        'agent' => 'Agent',
        'admin' => 'Admin',
        'system' => 'System',
    ];

    protected $fillable = [
        'member_id',
        'member_name',
        'member_phone',
        'sponsor_member_id',
        'sponsor_name',
        'sponsor_phone',
        'equb_membership_id',
        'equb_group_id',
        'equb_name',
        'equb_package_id',
        'package_name',
        'is_group_equb',
        'contribution_amount',
        'contribution_frequency_days',
        'role',
        'source',
        'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'is_group_equb' => 'boolean',
            'contribution_amount' => 'decimal:2',
            'contribution_frequency_days' => 'integer',
            'joined_at' => 'datetime',
        ];
    }

    /**
     * The row for a place that has just been taken.
     */
    public static function recordFor(EqubMembership $membership): self
    {
        $membership->loadMissing(['equbGroup.package', 'member.user', 'sponsor.user']);

        $group = $membership->equbGroup;
        $member = $membership->member;
        $sponsor = $membership->sponsor;
        $isSeat = $membership->member_id === null;

        $role = $membership->role;

        return static::create([
            'member_id' => $membership->member_id,
            'member_name' => $isSeat
                ? (trim((string) $membership->responsibility_name) ?: null)
                : ($member?->full_name ?: $member?->user?->name),
            'member_phone' => $isSeat ? $membership->responsibility_phone : $member?->user?->phone,
            'sponsor_member_id' => $membership->sponsor_member_id,
            'sponsor_name' => $sponsor?->full_name ?: $sponsor?->user?->name,
            'sponsor_phone' => $sponsor?->user?->phone,
            'equb_membership_id' => $membership->id,
            'equb_group_id' => $membership->equb_group_id,
            'equb_name' => $group?->name,
            'equb_package_id' => $group?->equb_package_id,
            'package_name' => $group?->package?->name,
            'is_group_equb' => $group?->owner_member_id !== null,
            'contribution_amount' => $membership->contribution_amount,
            'contribution_frequency_days' => $membership->contribution_frequency_days,
            'role' => $role instanceof \BackedEnum ? $role->value : $role,
            'source' => static::currentSource(),
            'joined_at' => $membership->created_at ?? Carbon::now(),
        ]);
    }

    /**
     * Where the join came from, read off the request that made it.
     *
     * The mobile app and the Dashen mini app call the same API; the mobile
     * app's HTTP client identifies itself as Dart, a web view as a browser.
     * Admin joins arrive through the panel (Livewire), not the API.
     */
    public static function currentSource(): string
    {
        if (app()->runningInConsole()) {
            return 'system';
        }

        $request = request();

        if ($request->is('api/agent/*')) {
            return 'agent';
        }

        if ($request->is('api/admin/*')) {
            return 'admin';
        }

        if ($request->is('api/*')) {
            return str_starts_with((string) $request->userAgent(), 'Dart/')
                ? 'mobile_app'
                : 'mini_app';
        }

        return 'admin';
    }

    /** "Daily", "Weekly", "Monthly" or "Every 14 days". */
    public function cycleLabel(): string
    {
        return match ($this->contribution_frequency_days) {
            null, 0 => '—',
            1 => 'Daily',
            7 => 'Weekly',
            30, 31 => 'Monthly',
            default => "Every {$this->contribution_frequency_days} days",
        };
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? (string) $this->source;
    }

    // ------------------------------------------------------------------
    // Live links, for the analysis screen.
    //
    // The copied columns above are the record of what was true at the moment
    // of joining and never change. These relations read what is true NOW —
    // whether the place is still active, what has been paid into it — so the
    // Join log can show both side by side. Either may be null: a membership
    // can be removed later, and a held seat has no member row.
    // ------------------------------------------------------------------

    public function membership(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(EqubMembership::class, 'equb_membership_id');
    }

    public function member(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    public function sponsor(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Member::class, 'sponsor_member_id');
    }

    /** Every contribution recorded against the place this row is about. */
    public function payments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(EqubPayment::class, 'equb_membership_id', 'equb_membership_id');
    }

    /** Rounds the Equb runs for (0 when the group no longer says). */
    public function totalRounds(): int
    {
        return max(0, (int) ($this->membership?->equbGroup?->duration_value ?? 0));
    }

    /**
     * Rounds the calendar has asked for so far: the join day is round 1 and
     * one more falls due every `frequency` days, capped at the Equb's length.
     * The same arithmetic as the receivables report, kept cheap enough to run
     * on every row of a table.
     */
    public function roundsDue(): int
    {
        $membership = $this->membership;
        $start = $membership?->join_date ?? $this->joined_at;
        $frequency = max(1, (int) ($membership?->contribution_frequency_days ?? $this->contribution_frequency_days ?? 1));

        if ($start === null || $start->isFuture()) {
            return 0;
        }

        $due = intdiv((int) $start->copy()->startOfDay()->diffInDays(now()->startOfDay()), $frequency) + 1;
        $total = $this->totalRounds();

        return $total > 0 ? min($due, $total) : $due;
    }

    /** Paid contributions, from withCount when the query loaded it. */
    public function paidRounds(): int
    {
        return (int) ($this->attributes['paid_count'] ?? $this->payments()->where('status', \App\Enums\EqubPaymentStatus::Paid)->count());
    }

    public function paidTotal(): float
    {
        return (float) ($this->attributes['paid_total'] ?? $this->payments()->where('status', \App\Enums\EqubPaymentStatus::Paid)->sum('amount'));
    }

    /** Rounds due and not paid. Never negative: paying ahead is not debt. */
    public function overdueRounds(): int
    {
        return max(0, $this->roundsDue() - $this->paidRounds());
    }

    public function overdueAmount(): float
    {
        $amount = (float) ($this->membership?->contribution_amount ?? $this->contribution_amount ?? 0);

        return round($this->overdueRounds() * $amount, 2);
    }

    /** 0–100: how much of the whole Equb this place has paid. */
    public function progressPercent(): int
    {
        $total = $this->totalRounds();

        return $total > 0 ? (int) min(100, round($this->paidRounds() / $total * 100)) : 0;
    }

    /**
     * One word for where the place stands today, for the table badge.
     *
     *   removed   the membership no longer exists
     *   left      cancelled / terminated / completed
     *   never     due rounds, nothing paid at all
     *   overdue   paid something, but behind
     *   ahead     paid more rounds than are due
     *   on_track  exactly up to date
     */
    public function health(): string
    {
        $membership = $this->membership;

        if (! $membership) {
            return 'removed';
        }

        $status = $membership->status instanceof \BackedEnum ? $membership->status->value : (string) $membership->status;

        if ($status !== 'active') {
            return 'left';
        }

        $due = $this->roundsDue();
        $paid = $this->paidRounds();

        return match (true) {
            $paid === 0 && $due > 0 => 'never',
            $paid < $due => 'overdue',
            $paid > $due => 'ahead',
            default => 'on_track',
        };
    }

    public const HEALTH = [
        'on_track' => ['On track', 'success'],
        'ahead' => ['Paid ahead', 'info'],
        'overdue' => ['Behind', 'warning'],
        'never' => ['Never paid', 'danger'],
        'left' => ['Left / closed', 'gray'],
        'removed' => ['Removed', 'gray'],
    ];
}
