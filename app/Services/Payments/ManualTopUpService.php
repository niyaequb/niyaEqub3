<?php

namespace App\Services\Payments;

use App\Enums\EqubMembershipStatus;
use App\Enums\EqubPaymentMethod;
use App\Enums\EqubPaymentStatus;
use App\Models\EqubMembership;
use App\Models\EqubPayment;
use App\Models\Member;
use App\Services\EqubMembershipService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One amount from one person, divided across the Equbs they pay for.
 *
 * THE CASE IT EXISTS FOR
 *
 * A member pays 30 ETB a round in one Equb and 70 ETB in another, and hands
 * over (or transfers) 100 ETB. Recording that as one 100 ETB contribution
 * against one place is wrong twice: one Equb is credited 70 ETB it was never
 * owed, and the other shows a round unpaid that was in fact paid.
 *
 * So the money is split, place by place, and every place gets one payment row
 * PER ROUND, each dated to the round it pays. That is the shape the schedule
 * (EqubMembership::paidRoundIndexes), the draw and the receivables report
 * already read, so nothing downstream has to learn about top-ups.
 *
 * WHOLE ROUNDS ONLY
 *
 * Each place takes whole contributions: 30, 60, 90 ... in the 30 ETB Equb. A
 * part-round would be counted by the schedule as a full round paid (a paid
 * row covers a round whatever its amount), which is how money gets invented.
 * Anything that does not divide is refused with the amount left over, and the
 * operator decides what to do with it.
 *
 * All rows of one top-up share a batch_reference (TOPUP-...), the Ref No and
 * the Reason, so the top-up can always be seen as the one event it was.
 */
class ManualTopUpService
{
    /**
     * Places this person pays for: their own, and those they hold for
     * "My Responsibility People". Active only — a closed place owes nothing.
     *
     * @return Collection<int, EqubMembership>
     */
    public function payableMemberships(int $memberId): Collection
    {
        return EqubMembership::query()
            ->with(['equbGroup.package', 'member.user', 'sponsor'])
            ->where(fn ($q) => $q->where('member_id', $memberId)->orWhere('sponsor_member_id', $memberId))
            ->where('status', EqubMembershipStatus::Active->value)
            ->orderBy('id')
            ->get();
    }

    public function contributionOf(EqubMembership $membership): float
    {
        $amount = (float) ($membership->contribution_amount ?: $membership->equbGroup?->fixed_contribution_amount ?: 0);

        return round($amount, 2);
    }

    /**
     * The rounds of this place still open, oldest first, as Y-m-d dates.
     *
     * Read from the same schedule the app shows. A round with a bank payment
     * still in flight (pending, under three hours old) is left out, so a
     * top-up can never land on top of a payment the bank is about to confirm.
     *
     * @return array<int, string>
     */
    public function openRounds(EqubMembership $membership): array
    {
        $inFlight = $membership->payments()
            ->where('status', EqubPaymentStatus::Pending->value)
            ->where('created_at', '>=', now()->subHours(3))
            ->pluck('payment_date')
            ->filter()
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->flip();

        return collect($membership->payment_schedule)
            ->filter(fn (array $round): bool => ($round['status'] ?? '') !== 'paid')
            ->map(fn (array $round): string => Carbon::parse($round['expected_date'])->toDateString())
            ->reject(fn (string $day): bool => isset($inFlight[$day]))
            ->values()
            ->all();
    }

    /** Open rounds whose date is today or earlier. */
    public function overdueRounds(EqubMembership $membership): int
    {
        $today = now()->toDateString();

        return count(array_filter($this->openRounds($membership), fn (string $d): bool => $d <= $today));
    }

    /**
     * Everything the Create page shows for one place.
     *
     * @return array<string, mixed>
     */
    public function describe(EqubMembership $membership): array
    {
        $open = $this->openRounds($membership);
        $today = now()->toDateString();
        $overdue = count(array_filter($open, fn (string $d): bool => $d <= $today));
        $amount = $this->contributionOf($membership);
        $group = $membership->equbGroup;

        return [
            'membership_id' => $membership->id,
            'equb' => $group?->name ?? ('Equb #'.$membership->equb_group_id),
            'package' => $group?->package?->name,
            'for' => $membership->isResponsibilitySeat() ? $membership->displayName() : null,
            'contribution' => $amount,
            'cycle_days' => (int) ($membership->contribution_frequency_days ?? $group?->contribution_frequency_days ?? 1),
            'open_rounds' => count($open),
            'overdue_rounds' => $overdue,
            'overdue_amount' => round($overdue * $amount, 2),
            'next_round' => $open[0] ?? null,
            'paid_total' => (float) $membership->total_paid,
        ];
    }

    /**
     * A suggested division of [$total] across this person's places.
     *
     * Debt first: every place is brought up to date, the most overdue first.
     * Whatever is left then pays rounds ahead, one round at a time across the
     * places in turn, so a prepayment is spread rather than all landing on one
     * Equb. Stops when the remainder is smaller than any contribution.
     *
     * @return array<int, array{membership_id:int, amount:float}>
     */
    public function suggest(int $memberId, float $total): array
    {
        $rows = $this->payableMemberships($memberId)
            ->map(fn (EqubMembership $m): array => $this->describe($m))
            ->filter(fn (array $row): bool => $row['contribution'] > 0)
            ->sortByDesc('overdue_amount')
            ->values()
            ->all();

        $alloc = array_fill(0, count($rows), 0);
        $remaining = round($total, 2);

        // 1. Arrears.
        foreach ($rows as $i => $row) {
            $rounds = min($row['overdue_rounds'], (int) floor(($remaining + 0.001) / $row['contribution']));
            if ($rounds > 0) {
                $alloc[$i] += $rounds;
                $remaining = round($remaining - $rounds * $row['contribution'], 2);
            }
        }

        // 2. Rounds ahead, round-robin.
        $progress = true;
        while ($remaining > 0 && $progress) {
            $progress = false;
            foreach ($rows as $i => $row) {
                if ($alloc[$i] < $row['open_rounds'] && $remaining + 0.001 >= $row['contribution']) {
                    $alloc[$i]++;
                    $remaining = round($remaining - $row['contribution'], 2);
                    $progress = true;
                }
            }
        }

        // Back in the original (id) order, every place listed even at zero.
        $byId = [];
        foreach ($rows as $i => $row) {
            $byId[$row['membership_id']] = round($alloc[$i] * $row['contribution'], 2);
        }

        return $this->payableMemberships($memberId)
            ->map(fn (EqubMembership $m): array => [
                'membership_id' => $m->id,
                'amount' => $byId[$m->id] ?? 0,
            ])
            ->values()
            ->all();
    }

    /**
     * Record the top-up. All or nothing.
     *
     * @param  array<int, array{membership_id:int|string, amount:float|string|null}>  $allocations
     * @return Collection<int, EqubPayment>
     *
     * @throws ValidationException
     */
    public function record(
        int $memberId,
        float $total,
        array $allocations,
        EqubPaymentMethod $method,
        EqubPaymentStatus $status,
        ?string $refNo,
        string $reason,
        ?int $recordedBy,
    ): Collection {
        $memberships = $this->payableMemberships($memberId)->keyBy('id');
        $lines = [];
        $sum = 0.0;

        foreach ($allocations as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }

            $membership = $memberships->get((int) ($row['membership_id'] ?? 0));
            if (! $membership) {
                throw ValidationException::withMessages([
                    'allocations' => 'One of the Equbs is not paid by this member, or is no longer active.',
                ]);
            }

            $contribution = $this->contributionOf($membership);
            $name = $membership->equbGroup?->name ?? 'Equb #'.$membership->equb_group_id;

            if ($contribution <= 0) {
                throw ValidationException::withMessages(['allocations' => "{$name} has no contribution amount set."]);
            }

            $rounds = $amount / $contribution;
            if (abs($rounds - round($rounds)) > 0.0001) {
                throw ValidationException::withMessages([
                    'allocations' => sprintf(
                        '%s takes whole rounds of %s ETB. %s ETB is not a whole number of rounds (nearest: %s or %s ETB).',
                        $name,
                        number_format($contribution, 2),
                        number_format($amount, 2),
                        number_format(floor($rounds) * $contribution, 2),
                        number_format(ceil($rounds) * $contribution, 2),
                    ),
                ]);
            }

            $rounds = (int) round($rounds);
            $open = $this->openRounds($membership);

            if ($rounds > count($open)) {
                throw ValidationException::withMessages([
                    'allocations' => sprintf('%s has only %d round(s) left to pay; %d were given.', $name, count($open), $rounds),
                ]);
            }

            $lines[] = [$membership, $contribution, array_slice($open, 0, $rounds)];
            $sum += $amount;
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['allocations' => 'Give an amount to at least one Equb.']);
        }

        if (abs(round($sum, 2) - round($total, 2)) > 0.009) {
            throw ValidationException::withMessages([
                'allocations' => sprintf(
                    'The Equbs add up to %s ETB but the amount received is %s ETB (%s ETB %s).',
                    number_format($sum, 2),
                    number_format($total, 2),
                    number_format(abs($total - $sum), 2),
                    $total > $sum ? 'not divided yet' : 'too much'
                ),
            ]);
        }

        $batch = 'TOPUP-'.strtoupper(Str::random(10));

        $payments = DB::transaction(function () use ($lines, $method, $status, $refNo, $reason, $recordedBy, $batch): Collection {
            $created = collect();

            foreach ($lines as [$membership, $contribution, $dates]) {
                foreach ($dates as $day) {
                    $created->push(EqubPayment::create([
                        'equb_membership_id' => $membership->id,
                        'amount' => $contribution,
                        'payment_date' => Carbon::parse($day)->setTimeFrom(now()),
                        'payment_method' => $method,
                        'status' => $status,
                        'batch_reference' => $batch,
                        'ref_no' => $refNo,
                        'reason' => $reason,
                        'recorded_by' => $recordedBy,
                    ]));
                }
            }

            return $created;
        });

        // The observer only completes a membership when a row CHANGES to
        // paid; rows created paid need the same check.
        if ($status === EqubPaymentStatus::Paid) {
            foreach ($lines as [$membership]) {
                rescue(fn () => app(EqubMembershipService::class)->completeIfEligible($membership->fresh()), null, true);
            }
        }

        return $payments;
    }

    /** Search members by name or phone, for the Create page's picker. */
    public function searchMembers(string $search, int $limit = 30): array
    {
        $term = '%'.trim($search).'%';

        return Member::query()
            ->with('user')
            ->where(fn ($q) => $q->where('full_name', 'like', $term)
                ->orWhereHas('user', fn ($u) => $u->where('phone', 'like', $term)->orWhere('name', 'like', $term)))
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (Member $m): array => [$m->id => $this->memberLabel($m)])
            ->all();
    }

    public function memberLabel(?Member $member): string
    {
        if (! $member) {
            return '—';
        }

        return trim(($member->full_name ?: $member->user?->name ?: 'Member #'.$member->id)
            .' · '.($member->user?->phone ?? ''), ' ·');
    }
}
