<?php

namespace App\Services\Equb;

use App\Enums\EqubGroupModerationStatus;
use App\Enums\EqubGroupStatus;
use App\Enums\EqubGroupVisibility;
use App\Enums\WinnerSelectionMode;
use App\Models\EqubGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Member groups inside a platform Equb.
 *
 * Example: Raha Daily is set to 3 members per group, joining closing 1 month
 * after the first member joins.
 *
 *   - Ali joins Raha Daily: he is placed in "Raha Daily 1", which is created
 *     on the spot. Its closing time is set to 1 month from now.
 *   - Sara joins: also Raha Daily 1 (2 of 3).
 *   - The month passes. Raha Daily 1 closes; the company takes the empty
 *     seat, so Ali and Sara compete as a group of 3 without waiting.
 *   - The admin changes the size to 5. The next member to join starts
 *     "Raha Daily 2" (5 members).
 *
 * Closing rules (set per Equb, copied onto each group when it is created):
 *   full        the group only closes when it is full; no company seats
 *   months      N months after the group's first member joined
 *   first_draw  when the Equb's first draw runs (the next draw that has a winner)
 * A group also stops taking people the moment it is full.
 */
class CircleService
{
    public function __construct(
        protected CompanySeatService $companySeats,
    ) {}

    /**
     * Save the Equb's settings. With $applyToOpen the open group takes the new
     * size and closing rule too, as long as it is not smaller than the number
     * of members already in it.
     *
     * @param  array{circle_size: int, circle_close_rule: string, circle_close_months?: ?int}  $data
     * @return array{success: bool, message: string}
     */
    public function saveSettings(EqubGroup $equb, array $data, bool $applyToOpen = false): array
    {
        $size = max(1, (int) $data['circle_size']);
        $rule = in_array($data['circle_close_rule'] ?? null, [EqubGroup::CLOSE_WHEN_FULL, EqubGroup::CLOSE_AFTER_MONTHS, EqubGroup::CLOSE_AT_FIRST_DRAW], true)
            ? $data['circle_close_rule']
            : EqubGroup::CLOSE_WHEN_FULL;
        $months = $rule === EqubGroup::CLOSE_AFTER_MONTHS ? max(1, min(24, (int) ($data['circle_close_months'] ?? 1))) : null;

        $equb->forceFill([
            'circle_size' => $size,
            'circle_close_rule' => $rule,
            'circle_close_months' => $months,
        ])->save();

        if (! $applyToOpen) {
            return ['success' => true, 'message' => 'Saved. New groups will use these settings.'];
        }

        $open = $this->openCircle($equb);

        if (! $open) {
            return ['success' => true, 'message' => 'Saved. There is no open group, so the next group will use these settings.'];
        }

        $members = $open->memberSeatCount();

        if ($size < $members) {
            return [
                'success' => true,
                'message' => "Saved for new groups. {$open->name} already has {$members} members, so its size was not lowered to {$size}.",
            ];
        }

        $open->forceFill(array_merge(
            ['max_members' => $size],
            $this->closingFields($rule, $months, $members > 0 ? $this->firstJoinAt($open) : null),
        ))->save();

        return ['success' => true, 'message' => "Saved. {$open->name} is now {$size} members."];
    }

    /**
     * The group a new member of this Equb goes into, made if there is none.
     * Call inside a transaction: it locks the Equb row so two members joining
     * at the same moment cannot both start a new group.
     */
    public function circleForJoin(EqubGroup $equb): EqubGroup
    {
        EqubGroup::whereKey($equb->id)->lockForUpdate()->first();

        return $this->openCircle($equb) ?? $this->createCircle($equb->fresh());
    }

    /** The group currently taking members, if any. */
    public function openCircle(EqubGroup $equb): ?EqubGroup
    {
        return $equb->circles()
            ->whereNull('company_filled_at')
            ->where('has_won_round', false)
            ->whereNotIn('status', [EqubGroupStatus::Cancelled->value, EqubGroupStatus::Completed->value])
            ->reorder('circle_number', 'desc')
            ->get()
            ->first(fn (EqubGroup $c): bool => ! $c->circleClosed());
    }

    /** A member has just joined this group: start its clock on the first one. */
    public function afterJoin(EqubGroup $circle): void
    {
        if (! $circle->isCircle()) {
            return;
        }

        $parent = $circle->parentGroup;

        if ($parent?->circle_close_rule === EqubGroup::CLOSE_AFTER_MONTHS
            && $circle->members_close_at === null
            && $circle->memberSeatCount() === 1) {
            $circle->forceFill([
                'members_close_at' => now()->addMonths(max(1, (int) $parent->circle_close_months)),
            ])->save();
        }
    }

    /**
     * Close a group now. The company takes its empty seats, unless the Equb
     * closes groups only when they are full.
     *
     * @return int Company seats added.
     */
    public function close(EqubGroup $circle): int
    {
        if ($circle->memberSeatCount() === 0) {
            // Nobody in it: nothing to compete with. Just stop it taking people.
            $circle->forceFill(['company_filled_at' => now(), 'status' => EqubGroupStatus::Cancelled])->save();

            return 0;
        }

        return $this->companySeats->fill($circle);
    }

    /**
     * Before a draw: groups set to close at the first draw close now, so they
     * go into it at full size with the company seats filled.
     */
    public function closeForDraw(EqubGroup $equb): void
    {
        $due = $equb->circles()
            ->where('close_on_first_draw', true)
            ->whereNull('company_filled_at')
            ->where('has_won_round', false)
            ->get();

        foreach ($due as $circle) {
            try {
                $this->close($circle);
            } catch (\Throwable $e) {
                Log::error("Closing group {$circle->id} before the draw failed: ".$e->getMessage());
            }
        }
    }

    protected function createCircle(EqubGroup $equb): EqubGroup
    {
        $number = (int) $equb->circles()->max('circle_number') + 1;
        $rule = $equb->circle_close_rule ?: EqubGroup::CLOSE_WHEN_FULL;

        return EqubGroup::create(array_merge([
            'equb_package_id' => $equb->equb_package_id,
            'owner_member_id' => null,
            'parent_equb_group_id' => $equb->id,
            'is_circle' => true,
            'circle_number' => $number,
            'name' => trim($equb->name).' '.$number,
            'visibility' => EqubGroupVisibility::Private,
            'moderation_status' => EqubGroupModerationStatus::Approved,
            'approved_at' => now(),
            'allow_member_invites' => false,
            'fixed_contribution_amount' => (float) ($equb->fixed_contribution_amount ?: $equb->contributionPerPerson()),
            'contribution_frequency_days' => max(1, (int) $equb->contribution_frequency_days),
            'duration_type' => $equb->duration_type,
            'duration_value' => $equb->duration_value,
            'duration_unit' => $equb->duration_unit ?? \App\Enums\EqubDurationUnit::Days,
            // Terms are read from the Equb (EqubGroup::termsContent()).
            'terms_content' => null,
            'registration_open_at' => now(),
            'equb_start_date' => $equb->equb_start_date,
            'equb_end_date' => $equb->equb_end_date,
            'max_members' => max(1, (int) $equb->circle_size),
            'status' => $equb->status === EqubGroupStatus::Running ? EqubGroupStatus::Running : EqubGroupStatus::Registration,
            'draw_type' => \App\Enums\EqubDrawType::Manual,
            'winner_selection_mode' => WinnerSelectionMode::Manual,
            'current_members_count' => 0,
        ], $this->closingFields($rule, $equb->circle_close_months, null)));
    }

    /** members_close_at / close_on_first_draw for a closing rule. */
    protected function closingFields(string $rule, ?int $months, $firstJoinAt): array
    {
        return [
            'close_on_first_draw' => $rule === EqubGroup::CLOSE_AT_FIRST_DRAW,
            'members_close_at' => $rule === EqubGroup::CLOSE_AFTER_MONTHS && $firstJoinAt
                ? \Illuminate\Support\Carbon::parse($firstJoinAt)->addMonths(max(1, (int) $months))
                : null,
        ];
    }

    protected function firstJoinAt(EqubGroup $circle): ?string
    {
        return $circle->memberships()->where('is_company_seat', false)->min('join_date');
    }
}
