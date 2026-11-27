<?php

namespace App\Models;

use App\Enums\EqubMembershipStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

class EqubMembership extends Model
{
    protected $fillable = ['equb_group_id', 'member_id', 'role', 'invited_by_member_id', 'cohort_id', 'contribution_amount', 'contribution_frequency_days', 'join_date', 'calculated_end_date', 'draw_position', 'has_won', 'win_date', 'status', 'last_overdue_notified_at', 'sponsor_member_id', 'responsibility_name', 'responsibility_phone', 'responsibility_relation', 'responsibility_note', 'draw_blocked_until', 'draw_block_reason', 'fraud_flagged_at', 'termination_requested_at', 'called_at', 'called_by', 'is_company_seat'];

    protected function casts(): array
    {
        return [
            'contribution_amount' => 'decimal:2',
            'join_date' => 'datetime',
            'calculated_end_date' => 'datetime',
            'win_date' => 'datetime',
            'has_won' => 'boolean',
            'status' => EqubMembershipStatus::class,
            'role' => \App\Enums\EqubMembershipRole::class,
            'last_overdue_notified_at' => 'datetime',
            // A hand-applied hold on this place in the draw. Separate from
            // arrears, which the schedule decides on its own and which clears
            // itself the moment the member catches up.
            'draw_blocked_until' => 'datetime',
            'fraud_flagged_at' => 'datetime',
            'termination_requested_at' => 'datetime',
            'called_at' => 'datetime',
            'is_company_seat' => 'boolean',
        ];
    }

    /** Call Center: who marked this place as "Called". */
    public function calledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'called_by');
    }

    public function isCalled(): bool
    {
        return $this->called_at !== null;
    }

    /** Calls the call center has made about this place, newest first. */
    public function callLogs(): HasMany
    {
        return $this->hasMany(CallCenterLog::class, 'equb_membership_id')->latest();
    }

    public function latestCallLog(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(CallCenterLog::class, 'equb_membership_id')->latestOfMany();
    }

    /** Every leave request this place has made, newest first. */
    public function leaveRequests(): HasMany
    {
        return $this->hasMany(EqubLeaveRequest::class, 'equb_membership_id')->latest();
    }

    /** The leave request still waiting for an admin, if there is one. */
    public function pendingLeaveRequest(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(EqubLeaveRequest::class, 'equb_membership_id')
            ->where('status', EqubLeaveRequest::STATUS_PENDING)
            ->latestOfMany();
    }

    public function hasPendingLeaveRequest(): bool
    {
        return $this->leaveRequests()->where('status', EqubLeaveRequest::STATUS_PENDING)->exists();
    }

    public function terminations(): HasMany
    {
        return $this->hasMany(EqubTermination::class, 'equb_membership_id')->latest();
    }

    public function equbGroup(): BelongsTo
    {
        return $this->belongsTo(EqubGroup::class, 'equb_group_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * The member answerable for a "My Responsibility People" seat.
     *
     * Set only on responsibility seats — a normal membership answers for
     * itself, and this stays null there rather than pointing back at the same
     * member twice.
     */
    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'sponsor_member_id');
    }

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(EqubPayment::class, 'equb_membership_id');
    }

    public function winsAsWinner(): HasMany
    {
        return $this->hasMany(EqubDraw::class, 'winner_membership_id');
    }

    /** Who invited this member into a group Equb, if anyone. */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'invited_by_member_id');
    }

    /** Rounds this membership was part of the winning group. */
    public function drawWins(): HasMany
    {
        return $this->hasMany(EqubDrawWinner::class, 'equb_membership_id');
    }

    public function isOwner(): bool
    {
        return $this->role === \App\Enums\EqubMembershipRole::Owner;
    }

    public function isEligibleForDraw(): bool
    {
        return $this->status === EqubMembershipStatus::Active && !$this->has_won;
    }

    /**
     * Where this membership stands against its own schedule: what is owed,
     * what was paid early, whether it has ever been late.
     *
     * Delegated rather than computed here, because the same arithmetic backs
     * the lottery, the receivables report and this accessor, and three copies
     * of it would drift. Not memoised on the model — a standing read after a
     * payment lands must reflect that payment.
     */
    public function standing(): \App\Support\Equb\MembershipStanding
    {
        return app(\App\Services\Equb\EqubStandingService::class)->for($this);
    }

    /** An operator has taken this place out of the draw, and the hold still holds. */
    public function isDrawBlockedByAdmin(): bool
    {
        return $this->draw_blocked_until !== null && $this->draw_blocked_until->isFuture();
    }

    // ------------------------------------------------------------------
    // My Responsibility People
    //
    // A seat held for someone with no Niya account: a child, an elderly
    // parent, a neighbour without a phone. It is a full membership — it pays
    // in every round and it can be drawn — but there is nobody behind it to
    // pay, to notify or to hand a payout to. The sponsor does all three.
    //
    // member_id is the discriminator rather than a separate flag column,
    // because the two can then never disagree: a seat with no account has no
    // member_id, and that is the same fact stated once.
    // ------------------------------------------------------------------

    public function isResponsibilitySeat(): bool
    {
        return $this->member_id === null && ! $this->is_company_seat;
    }

    // ------------------------------------------------------------------
    // Company seats
    //
    // When a Group Equb's member closing time passes with seats still empty,
    // the company takes them (see FillCompanySeatsCommand). Such a seat has
    // no member and no sponsor: the company funds it, it never blocks the
    // group for arrears, and if the group wins, its share goes back to the
    // company rather than to anybody in the circle.
    // ------------------------------------------------------------------

    public function isCompanySeat(): bool
    {
        return (bool) $this->is_company_seat;
    }

    public function scopeCompanySeats($query)
    {
        return $query->where('is_company_seat', true);
    }

    /** Everyone except company seats: the people who actually pay in. */
    public function scopeMemberSeats($query)
    {
        return $query->where(fn ($q) => $q->where('is_company_seat', false)->orWhereNull('is_company_seat'));
    }

    /** Seats held on someone else's behalf. */
    public function scopeResponsibilitySeats($query)
    {
        return $query->whereNull('member_id')->where('is_company_seat', false);
    }

    /** Memberships belonging to a real Niya account. */
    public function scopeRealMembers($query)
    {
        return $query->whereNotNull('member_id');
    }

    public function scopeSponsoredBy($query, int $memberId)
    {
        return $query->where('sponsor_member_id', $memberId);
    }

    /**
     * Who owes the money on this seat, and who receives its payout.
     *
     * Every financial question about a membership goes through here rather
     * than reading member_id directly, so a responsibility seat cannot end up
     * with an obligation nobody is attached to.
     */
    public function payerMemberId(): ?int
    {
        return $this->member_id ?? $this->sponsor_member_id;
    }

    public function payerMember(): ?Member
    {
        return $this->member ?? $this->sponsor;
    }

    /** The account that gets the push notification or SMS for this seat. */
    public function payerUser(): ?User
    {
        return $this->payerMember()?->user;
    }

    /**
     * The name to show wherever a member name would appear.
     *
     * A responsibility seat shows the name the sponsor typed in, never the
     * sponsor's own — the point of the feature is that the circle can see who
     * each seat is for.
     */
    public function displayName(): string
    {
        if ($this->isCompanySeat()) {
            return 'Niya company seat';
        }

        if ($this->isResponsibilitySeat()) {
            return trim((string) $this->responsibility_name) ?: 'Responsibility seat';
        }

        return (string) ($this->member?->full_name
            ?? $this->member?->user?->name
            ?? 'Member');
    }

    /** True when [$memberId] is the person answerable for this seat. */
    public function isPayableBy(?int $memberId): bool
    {
        return $memberId !== null && (int) $this->payerMemberId() === (int) $memberId;
    }

    // ------------------------------------------------------------------
    // Exit rules
    //
    // An Equb only works because the person who collects the pot in round 1
    // keeps paying until round N. If they can walk away the moment the money
    // lands, everyone still waiting for a turn has funded a payout they will
    // never get back — the circle does not just lose a member, it loses the
    // money.
    //
    // Every exit path funnels through exitBlockReason() so the rule lives in
    // exactly one place: a member leaving voluntarily, an owner removing
    // someone, and (with an explicit override) support closing an account.
    // ------------------------------------------------------------------

    /**
     * Has this membership already collected a payout?
     *
     * Checks three sources rather than trusting the flag alone. `has_won` is
     * what the draw sets, but it is a denormalised boolean on a mutable row;
     * the draw tables are the ledger. If any of them says this membership took
     * money, it took money.
     */
    public function hasReceivedPayout(): bool
    {
        if ($this->has_won) {
            return true;
        }

        // Group Equb: one round can produce several winners.
        if ($this->drawWins()->exists()) {
            return true;
        }

        // Platform Equb: single winner recorded on the draw itself.
        return $this->winsAsWinner()->exists();
    }

    /** Total actually awarded to this membership across every round. */
    public function totalWonAmount(): float
    {
        return (float) $this->drawWins()->sum('amount_won');
    }

    /**
     * Why this membership cannot leave the Equb, or null if it may.
     *
     * Returns a sentence meant to be shown to the person, not an error code —
     * someone being told they cannot leave deserves to know what they still
     * owe and why.
     */
    public function exitBlockReason(): ?string
    {
        if ($this->hasReceivedPayout()) {
            $outstanding = $this->remaining_amount;

            if ($outstanding > 0) {
                return 'You have already received your Equb payout, so this Equb cannot be left. '
                    .number_format($outstanding, 2).' ETB is still owed to the other members.';
            }

            // Paid up in full. Still not a "leave" — the membership is finished,
            // and deleting it would erase the draw history that proves the
            // payout was earned and settled.
            return 'You have already received your Equb payout. This Equb is complete and stays on your record.';
        }

        if ($this->payments()->where('status', \App\Enums\EqubPaymentStatus::Paid)->exists()) {
            return 'You have already made contributions to this Equb. Contact support to arrange a refund before leaving.';
        }

        return null;
    }

    public function canExit(): bool
    {
        return $this->exitBlockReason() === null;
    }

    // ------------------------------------------------------------------
    // Leave requests
    //
    // exitBlockReason() above is the rule for leaving INSTANTLY, which
    // deletes the membership and is only safe with nothing paid. A member
    // who has paid but not won may still leave — by asking. The request
    // waits for an admin, and on approval they get back what they paid less
    // the company fee. These methods are that second path.
    // ------------------------------------------------------------------

    /**
     * Why this place cannot ask to leave, or null if it may.
     *
     * Winning is the hard line: once the pot has been collected the money
     * belongs to everyone still waiting.
     */
    public function leaveRequestBlockReason(): ?string
    {
        if ($this->isCompanySeat()) {
            return 'Company seats cannot leave.';
        }

        if ($this->status !== EqubMembershipStatus::Active) {
            return 'This Equb membership is no longer active.';
        }

        if ($this->hasReceivedPayout()) {
            return $this->exitBlockReason()
                ?? 'You have already won this Equb, so it cannot be left.';
        }

        if ($this->hasPendingLeaveRequest()) {
            return 'Your request to leave is waiting for approval.';
        }

        return null;
    }

    /** Whether to show the Leave button at all. */
    public function canRequestLeave(): bool
    {
        return $this->leaveRequestBlockReason() === null;
    }

    /** Leaving now would need an admin's approval (money has been paid). */
    public function leaveNeedsApproval(): bool
    {
        return ! $this->canExit();
    }

    /** The company fee kept on a refund, in percent. Defaults to 5. */
    public static function leaveFeePercent(): float
    {
        $stored = app(\App\Services\SettingsService::class)->get('equb.leave_fee_percent');
        $value = ($stored === null || $stored === '') ? config('equb.leave_fee_percent', 5) : $stored;

        return max(0.0, min(100.0, (float) $value));
    }

    /**
     * What leaving would return right now.
     *
     * @return array{paid_amount: float, fee_percent: float, fee_amount: float, refund_amount: float}
     */
    public function leavePreview(): array
    {
        $paid = round($this->total_paid, 2);
        $percent = static::leaveFeePercent();
        $fee = round($paid * $percent / 100, 2);

        return [
            'paid_amount' => $paid,
            'fee_percent' => $percent,
            'fee_amount' => $fee,
            'refund_amount' => round(max(0, $paid - $fee), 2),
        ];
    }

    /** Won, and paid every round owed. Nothing outstanding. */
    public function isSettled(): bool
    {
        return $this->hasReceivedPayout() && $this->remaining_amount <= 0;
    }

    public function getTotalPaidAttribute(): float
    {
        return (float) $this->payments()->where('status', \App\Enums\EqubPaymentStatus::Paid)->sum('amount');
    }

    public function getExpectedTotalAmountAttribute(): float
    {
        $group = $this->equbGroup;
        if (!$group) {
            return 0.0;
        }

        $rounds = 0;
        if ($group->duration_type === \App\Enums\EqubDurationType::PerMember) {
            // For PerMember, we expect as many rounds as there are members (max or current).
            // Using max_members as the primary target, fallback to current_members_count.
            $rounds = $group->max_members ?? ($group->current_members_count ?? 0);
        } elseif ($group->duration_type === \App\Enums\EqubDurationType::Fixed) {
            // there is duration value and unit, we can calculate rounds based on the contribution frequency and also there is a contribution freq
            // based on this
            $rounds = (int) $group->duration_value ?? 0;
        }

        return (float) (($this->contribution_amount ?? 0) * $rounds);
    }

    public function getRemainingAmountAttribute(): float
    {
        return max(0, $this->expected_total_amount - $this->total_paid);
    }

    /**
     * Generate the expected payment schedule based on join date, rounds, and frequency.
     * Matches against actual paid contributions to determine status.
     *
     * WHICH ROUNDS ARE PAID — see paidRoundIndexes(). A round used to count as
     * paid when its position was below the number of paid contributions, so
     * the first N rounds went green for N payments whatever dates they were
     * for. The payment guard (EqubPaymentController::roundStatus) decides by
     * the date instead, and the two disagreed as soon as a member skipped a
     * day: the app offered a round the guard refused as "already paid", and
     * the round really still open — often the last one — could never be paid.
     */
    public function getPaymentScheduleAttribute(): array
    {
        $group = $this->equbGroup;
        if (!$group) {
            return [];
        }

        $rounds = 0;
        // if ($group->duration_type === \App\Enums\EqubDurationType::PerMember) {
        //     $rounds = $group->max_members ?? $group->current_members_count ?? 0;
        // } elseif ($group->duration_type === \App\Enums\EqubDurationType::Fixed) {
        $rounds = (int) $group->duration_value ?? 0;
        // }

        if ($rounds <= 0) {
            return [];
        }

        $dates = [];

        for ($i = 0; $i < $rounds; $i++) {
            $expectedDate = $this->join_date->copy();

            // Advance by intervals
            if ($i > 0) {
                $expectedDate->addDays($i * $this->contribution_frequency_days);
            }

            $dates[] = $expectedDate;
        }

        $paid = $this->paidRoundIndexes($dates);
        $schedule = [];

        foreach ($dates as $i => $expectedDate) {
            $schedule[] = [
                'round' => $i + 1,
                'expected_date' => $expectedDate->toIso8601String(),
                'amount' => (float) $this->contribution_amount,
                'status' => isset($paid[$i]) ? 'paid' : 'pending',
            ];
        }

        return $schedule;
    }

    /**
     * Which rounds (0-based positions in $dates) count as paid.
     *
     * The same rule as the payment guard and the app (PaymentCalculator
     * .paidRoundIndexes): a paid contribution covers the round on ITS OWN
     * DATE. Only a contribution dated for no round — recorded by hand, or a
     * second one for a day already covered — fills the earliest round still
     * open, so nothing that was paid is ever lost from the count.
     *
     * @param  array<int, \Carbon\CarbonInterface>  $dates
     * @return array<int, true>
     */
    protected function paidRoundIndexes(array $dates): array
    {
        $roundByDay = [];
        foreach ($dates as $i => $date) {
            $roundByDay[$date->toDateString()] ??= $i;
        }

        $paidOn = $this->payments()
            ->where('status', \App\Enums\EqubPaymentStatus::Paid)
            ->orderBy('payment_date')
            ->orderBy('id')
            ->pluck('payment_date');

        $paid = [];
        $unmatched = 0;

        foreach ($paidOn as $paymentDate) {
            $round = null;

            if ($paymentDate !== null) {
                $day = $paymentDate instanceof \DateTimeInterface
                    ? \Illuminate\Support\Carbon::instance($paymentDate)->toDateString()
                    : \Illuminate\Support\Carbon::parse($paymentDate)->toDateString();
                $round = $roundByDay[$day] ?? null;
            }

            if ($round !== null && ! isset($paid[$round])) {
                $paid[$round] = true;

                continue;
            }

            $unmatched++;
        }

        for ($i = 0, $n = count($dates); $i < $n && $unmatched > 0; $i++) {
            if (! isset($paid[$i])) {
                $paid[$i] = true;
                $unmatched--;
            }
        }

        return $paid;
    }

    /**
     * The next draw this member can still wait for: the first round on their
     * schedule that is today or later.
     *
     * Today counts until today's draw has run. A date that has gone by is
     * never returned. This used to pick the round NEAREST to today in either
     * direction, so the day after a draw the app announced "Next draw" for
     * yesterday, and once the last round was behind it, for that one forever.
     * A round in the past has either been drawn or is overdue; neither is a
     * draw anybody can wait for.
     *
     * Null when no round is left, and the app then shows no next draw.
     */
    public function getNextDrawDateAttribute(): ?\Carbon\Carbon
    {
        $schedule = $this->payment_schedule;

        if (empty($schedule)) {
            return null;
        }

        $today = now()->startOfDay();
        $drawnToday = null;

        $dates = collect($schedule)
            ->map(fn (array $round) => \Carbon\Carbon::parse($round['expected_date'])->startOfDay())
            ->sort()
            ->values();

        foreach ($dates as $date) {
            if ($date->lt($today)) {
                continue;
            }

            if ($date->isSameDay($today)) {
                // Asked only when a round actually falls today.
                $drawnToday ??= $this->equbGroup?->draws()->whereDate('draw_date', $today)->exists() ?? false;

                if ($drawnToday) {
                    continue;
                }
            }

            return $date;
        }

        return null;
    }
}
