<?php

namespace App\Services\Equb;

use App\Enums\EqubGroupStatus;
use App\Models\EqubGroup;
use App\Services\EqubMembershipService;
use App\Services\FcmService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fills the empty seats of a Group Equb with company-funded seats.
 *
 * A Group Equb says how many members it needs (max_members) and when joining
 * closes (members_close_at). If the closing time passes with, say, 1 of 3
 * seats taken, the company takes the other 2. The member who joined then has
 * a full 3-seat group in the draw straight away instead of waiting for people
 * who may never come; the company pays those seats' contributions, and if the
 * group wins, the company's share comes back to the company.
 *
 * Runs once per group: company_filled_at marks it done, so a seat freed later
 * (a member who leaves) is not silently refilled.
 */
class CompanySeatService
{
    public function __construct(
        protected EqubMembershipService $memberships,
    ) {}

    /** Groups whose closing time has passed and that have not been filled yet. */
    public function dueGroups(): Collection
    {
        return EqubGroup::query()
            // Member-created Group Equbs and the groups the system makes.
            ->where(fn ($q) => $q->whereNotNull('owner_member_id')->orWhere('is_circle', true))
            ->whereNotNull('max_members')
            ->whereNotNull('members_close_at')
            ->where('members_close_at', '<=', now())
            ->whereNull('company_filled_at')
            ->whereNotIn('status', [EqubGroupStatus::Cancelled->value, EqubGroupStatus::Completed->value])
            ->get();
    }

    /**
     * Fill one group's empty seats.
     *
     * @return int How many company seats were added.
     */
    public function fill(EqubGroup $group): int
    {
        try {
            $added = DB::transaction(function () use ($group): int {
                /** @var EqubGroup|null $fresh */
                $fresh = EqubGroup::whereKey($group->getKey())->lockForUpdate()->first();

                if (! $fresh || $fresh->company_filled_at !== null) {
                    return 0;
                }

                $seats = $fresh->seatsToFill();

                for ($i = 0; $i < $seats; $i++) {
                    $this->memberships->createCompanySeat($fresh);
                }

                $fresh->forceFill([
                    'company_filled_at' => now(),
                    'company_seats' => (int) $fresh->company_seats + $seats,
                ])->save();

                return $seats;
            });
        } catch (\Throwable $e) {
            Log::error("Could not fill company seats on group {$group->id}: ".$e->getMessage(), ['exception' => $e]);

            return 0;
        }

        if ($added > 0) {
            $this->notifyOwner($group->fresh(['owner.user']), $added);
        }

        return $added;
    }

    /** @return array{groups: int, seats: int} */
    public function fillDue(): array
    {
        $groups = 0;
        $seats = 0;

        foreach ($this->dueGroups() as $group) {
            $added = $this->fill($group);
            $groups++;
            $seats += $added;
        }

        return ['groups' => $groups, 'seats' => $seats];
    }

    protected function notifyOwner(?EqubGroup $group, int $added): void
    {
        $userId = $group?->owner?->user?->id;

        if (! $userId) {
            return;
        }

        try {
            app(FcmService::class)->sendToUser($userId, [
                'type' => 'equb_company_seats_filled',
                'equb_group_id' => (string) $group->id,
                'company_seats' => (string) $added,
            ], 'Your group is complete', "Joining closed for {$group->name}. Niya filled {$added} empty seat(s), so your group is ready for the draw.");
        } catch (\Throwable $e) {
            Log::warning('Company seat notification failed: '.$e->getMessage());
        }
    }
}
