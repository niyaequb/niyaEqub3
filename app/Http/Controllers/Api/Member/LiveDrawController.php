<?php

namespace App\Http\Controllers\Api\Member;

use App\Http\Controllers\Controller;
use App\Models\EqubMembership;
use App\Models\LiveDrawSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The live draw, as the app sees it.
 *
 *   GET member/live-draws/active   is a draw live for me right now?
 *   GET member/live-draws/{id}     the wheel, polled about once a second
 *
 * A member sees a session only if they hold a place (their own, or one they
 * pay for) in a group on that wheel. Group names are never sent: the wheel
 * reads "Member 1", "Group 3"… and the member's own place is marked.
 */
class LiveDrawController extends Controller
{
    /** @return array<int, int> */
    protected function myGroupIds(Request $request): array
    {
        $member = $request->user()?->member;

        if (! $member) {
            return [];
        }

        return EqubMembership::query()
            ->where(fn ($q) => $q->where('member_id', $member->id)->orWhere('sponsor_member_id', $member->id))
            ->where('status', '!=', 'cancelled')
            ->pluck('equb_group_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @return array<int, int> */
    protected function myMembershipIds(Request $request): array
    {
        $member = $request->user()?->member;

        if (! $member) {
            return [];
        }

        return EqubMembership::query()
            ->where(fn ($q) => $q->where('member_id', $member->id)->orWhere('sponsor_member_id', $member->id))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    protected function concerns(LiveDrawSession $session, array $mine): bool
    {
        if (in_array((int) $session->equb_group_id, $mine, true)) {
            return true;
        }

        // In member mode the wheel's ids are memberships, not groups.
        return ! $session->isMemberMode()
            && array_intersect(array_map('intval', $session->group_ids ?? []), $mine) !== [];
    }

    public function active(Request $request): JsonResponse
    {
        $mine = $this->myGroupIds($request);

        $sessions = $mine === [] ? collect() : LiveDrawSession::query()
            ->live()
            ->latest('id')
            ->limit(20)
            ->get()
            ->filter(fn (LiveDrawSession $s): bool => $this->concerns($s, $mine))
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => $sessions->map(fn (LiveDrawSession $s): array => [
                'id' => $s->id,
                'equb_name' => $s->equb_name,
                'round_number' => $s->round_number,
                'phase' => $s->state['phase'] ?? 'waiting',
                'viewers' => $s->viewerCount(),
            ])->all(),
        ]);
    }

    public function show(Request $request, LiveDrawSession $session): JsonResponse
    {
        $mine = $this->myGroupIds($request);

        // Results stay readable for two hours after the host ends the live.
        $recent = $session->ended_at === null || $session->ended_at->gte(now()->subHours(2));

        if (! $this->concerns($session, $mine) || ! $recent) {
            return response()->json(['status' => 'error', 'message' => 'This live draw is not available.'], 404);
        }

        if ($session->isLive()) {
            $session->touchViewer((int) $request->user()->id);
        }

        return response()->json([
            'status' => 'success',
            'data' => $session->toMemberPayload($mine, $this->myMembershipIds($request)),
        ]);
    }
}
