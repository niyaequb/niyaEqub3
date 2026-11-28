<?php

namespace App\Services\Equb;

use App\Enums\EqubGroupStatus;
use App\Enums\EqubMembershipStatus;
use App\Enums\EqubPaymentStatus;
use App\Models\EqubGroup;
use App\Models\EqubPayment;
use App\Services\GroupEqubLotteryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything the Draw Lottery page and the Live Draw screen show about a
 * platform Equb before a round is run: each Group Equb in the pool, what its
 * members have paid in, what the company is funding, what it would win, and
 * its chance of winning.
 *
 * Read-only. The draw itself is GroupEqubLotteryService::draw().
 *
 * THE MONEY, PER GROUP
 *
 *   per person      the parent Equb's contribution per person per round
 *   rounds          the parent Equb's number of rounds (duration_value)
 *   paid in         contributions marked Paid on the group's member seats
 *   company fund    company seats x per person x rounds due so far
 *   pot if it wins  every seat x per person x rounds (the full term)
 *   members win     member seats x per person x rounds — the pot without the
 *                   company's share, which is what the people in the group
 *                   actually take home
 *   company share   company seats x per person x rounds — returned to the
 *                   company if the group wins
 */
class DrawBoardService
{
    public function __construct(
        protected GroupEqubLotteryService $lottery,
    ) {}

    /** Platform Equbs a round can be run on, id => label. */
    public function equbOptions(): array
    {
        return EqubGroup::query()
            ->whereNull('owner_member_id')
            ->where('is_circle', false)
            ->whereNotIn('status', [EqubGroupStatus::Cancelled->value])
            ->orderBy('name')
            ->get(['id', 'name', 'status'])
            ->mapWithKeys(fn (EqubGroup $g): array => [
                $g->id => $g->name.' ('.($g->status?->value ?? '').')',
            ])
            ->toArray();
    }

    /**
     * @return array{
     *     equb: ?EqubGroup,
     *     per_person: float,
     *     rounds: int,
     *     round_number: int,
     *     rows: Collection<int, array<string, mixed>>,
     *     totals: array<string, float|int>,
     *     won: Collection<int, array<string, mixed>>
     * }
     */
    public function board(?int $equbId): array
    {
        $parent = $equbId ? EqubGroup::with('package')->find($equbId) : null;

        $empty = [
            'equb' => $parent,
            'per_person' => 0.0,
            'rounds' => 0,
            'round_number' => 1,
            'rows' => collect(),
            'totals' => $this->totals(collect()),
            'won' => collect(),
        ];

        if (! $parent || $parent->isMemberCreated()) {
            return $empty;
        }

        $perPerson = (float) $parent->contributionPerPerson();
        $rounds = max(1, (int) $parent->totalRounds());

        $screened = $this->lottery->screen($parent);

        $groupIds = $screened->map(fn (array $r): int => (int) $r['group']->id)->all();

        // Paid in, per group, from member seats only — one query for the lot.
        $paidByGroup = $groupIds === [] ? collect() : EqubPayment::query()
            ->join('equb_memberships', 'equb_memberships.id', '=', 'equb_payments.equb_membership_id')
            ->whereIn('equb_memberships.equb_group_id', $groupIds)
            ->where('equb_memberships.is_company_seat', false)
            ->where('equb_payments.status', EqubPaymentStatus::Paid->value)
            ->groupBy('equb_memberships.equb_group_id')
            ->selectRaw('equb_memberships.equb_group_id as gid, SUM(equb_payments.amount) as total')
            ->pluck('total', 'gid');

        $eligibleWeight = (float) $screened
            ->filter(fn (array $r): bool => $r['eligible'])
            ->sum(fn (array $r): float => (float) $r['weight']);

        $rows = $screened->map(function (array $r) use ($perPerson, $rounds, $paidByGroup, $eligibleWeight): array {
            /** @var EqubGroup $group */
            $group = $r['group'];
            $memberSeats = (int) ($r['member_seats'] ?? $r['head_count']);
            $companySeats = (int) ($r['company_seats'] ?? 0);
            $heads = $memberSeats + $companySeats;
            $due = $this->roundsDue($group, $rounds);

            return [
                'id' => (int) $group->id,
                'name' => (string) $group->name,
                'owner' => (string) ($group->owner?->full_name ?? $group->owner?->user?->name ?? '—'),
                'target' => $group->max_members ? (int) $group->max_members : null,
                'members_close_at' => $group->members_close_at,
                'member_seats' => $memberSeats,
                'company_seats' => $companySeats,
                'head_count' => $heads,
                'eligible' => (bool) $r['eligible'],
                'reason' => $r['reason'],
                'blockers' => $r['blockers']
                    ->take(3)
                    ->map(fn ($e): string => $e->name.' ('.number_format((float) $e->standing->arrears, 2).' ETB)')
                    ->implode(', '),
                'weight' => (float) $r['weight'],
                'odds' => $r['eligible'] && $eligibleWeight > 0 ? round($r['weight'] / $eligibleWeight * 100, 2) : 0.0,
                'rounds_due' => $due,
                'paid_in' => round((float) ($paidByGroup[$group->id] ?? 0), 2),
                'company_fund' => round($companySeats * $perPerson * $due, 2),
                'pot' => round($heads * $perPerson * $rounds, 2),
                'members_win' => round($memberSeats * $perPerson * $rounds, 2),
                'per_member_win' => round($perPerson * $rounds, 2),
                'company_share' => round($companySeats * $perPerson * $rounds, 2),
            ];
        })
            ->sortBy([['eligible', 'desc'], ['odds', 'desc'], ['name', 'asc']])
            ->values();

        $won = $parent->subGroups()
            ->where(fn ($q) => $q->whereNotNull('owner_member_id')->orWhere('is_circle', true))
            ->where('has_won_round', true)
            ->orderByDesc('won_round_at')
            ->get(['id', 'name', 'won_round_at', 'current_members_count', 'company_seats'])
            ->map(fn (EqubGroup $g): array => [
                'id' => $g->id,
                'name' => $g->name,
                'won_at' => $g->won_round_at,
                'seats' => (int) $g->current_members_count,
                'company_seats' => (int) $g->company_seats,
            ]);

        return [
            'equb' => $parent,
            'per_person' => $perPerson,
            'rounds' => $rounds,
            'round_number' => $parent->nextRoundNumber(),
            'rows' => $rows,
            'totals' => $this->totals($rows),
            'won' => $won,
        ];
    }

    /**
     * The pool as the Live Draw wheel needs it: eligible groups only, with a
     * colour slot and their share of the wheel.
     *
     * @return array<int, array<string, mixed>>
     */
    public function wheel(?int $equbId): array
    {
        return $this->board($equbId)['rows']
            ->filter(fn (array $r): bool => $r['eligible'])
            ->values()
            ->map(fn (array $r, int $i): array => [
                'id' => $r['id'],
                'name' => $r['name'],
                'owner' => $r['owner'],
                'seats' => $r['head_count'],
                'member_seats' => $r['member_seats'],
                'company_seats' => $r['company_seats'],
                'odds' => $r['odds'],
                'pot' => $r['pot'],
                'members_win' => $r['members_win'],
            ])
            ->all();
    }

    /** @param  Collection<int, array<string, mixed>>  $rows */
    protected function totals(Collection $rows): array
    {
        $eligible = $rows->where('eligible', true);

        return [
            'groups' => $rows->count(),
            'eligible_groups' => $eligible->count(),
            'held_groups' => $rows->count() - $eligible->count(),
            'member_seats' => (int) $eligible->sum('member_seats'),
            'company_seats' => (int) $eligible->sum('company_seats'),
            'paid_in' => round((float) $rows->sum('paid_in'), 2),
            'company_fund' => round((float) $rows->sum('company_fund'), 2),
            'members_win' => round((float) $eligible->sum('members_win'), 2),
            'company_share' => round((float) $eligible->sum('company_share'), 2),
        ];
    }

    /**
     * Rounds that have fallen due for this group so far, capped at the term.
     * Counted from the group's start (or its first seat) at the contribution
     * frequency, today included.
     */
    protected function roundsDue(EqubGroup $group, int $rounds): int
    {
        $start = $group->equb_start_date
            ?? $group->memberships()->where('status', EqubMembershipStatus::Active)->min('join_date');

        if (! $start) {
            return 0;
        }

        $start = Carbon::parse($start)->startOfDay();

        if ($start->isFuture()) {
            return 0;
        }

        $frequency = max(1, (int) ($group->contribution_frequency_days ?: 1));
        $due = intdiv((int) $start->diffInDays(now()->startOfDay()), $frequency) + 1;

        return max(0, min($rounds, $due));
    }
}
