<?php

namespace App\Http\Controllers\Api\Member;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Member\JoinEqubRequest;
use App\Http\Resources\Api\EqubMembershipResource;
use App\Models\EqubMembership;
use App\Services\Equb\EqubLeaveService;
use App\Services\EqubMembershipService;
use App\Services\FcmService;
use App\Services\Payments\PaymentSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Membership participation: joining an Equb, viewing places held, and leaving.
 *
 * A membership is the unit of obligation — every contribution is made against a membership
 * identifier, never against a member. One member may hold several memberships in the same
 * group where they sponsor places for people without accounts, so pass
 * `include_responsibility=1` when the caller's full liability is needed.
 *
 * @group Member · Memberships
 * @authenticated
 */
class EqubMembershipController extends Controller
{
    /**
     * List current user's Equb memberships.
     */
    public function index(Request $request): JsonResponse
    {
        $member = $request->user()?->member;
        if (! $member) {
            return response()->json(['status' => 'error', 'message' => 'Member profile not found.'], 404);
        }

        $query = EqubMembership::query()
            ->with(['equbGroup.package', 'member.user', 'sponsor.user', 'payments', 'winsAsWinner']);

        // Default: only the member's own memberships, so "My Equbs" keeps
        // meaning the Equbs they are personally in. Pass
        // include_responsibility=1 to also get the places they hold for other
        // people, which they owe contributions on — the group screen uses this
        // to list everything the member has to pay in one go.
        if ($request->boolean('include_responsibility')) {
            $query->where(fn ($q) => $q
                ->where('member_id', $member->id)
                ->orWhere('sponsor_member_id', $member->id));
        } else {
            $query->where('member_id', $member->id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $memberships = $query->latest('join_date')->paginate($request->input('per_page', 15));

        // The Payments screen reads this. Contributions still waiting on the
        // bank are checked after the response, so the next visit shows them
        // settled instead of as past due. See
        // PaymentSettlementService::verifyPendingAfterResponse().
        app(PaymentSettlementService::class)->verifyPendingAfterResponse(
            collect($memberships->items())->flatMap(fn ($membership) => $membership->payments)
        );

        return response()->json([
            'status' => 'success',
            'data'   => EqubMembershipResource::collection($memberships),
            'meta'   => [
                'current_page' => $memberships->currentPage(),
                'last_page'    => $memberships->lastPage(),
                'per_page'     => $memberships->perPage(),
                'total'        => $memberships->total(),
            ],
        ]);
    }

    /**
     * Show one of my memberships.
     */
    public function show(Request $request, EqubMembership $equbMembership): JsonResponse
    {
        $member = $request->user()?->member;
        if (! $member) {
            return response()->json(['status' => 'error', 'message' => 'Member profile not found.'], 404);
        }
        // isPayableBy() lets a sponsor open a place they are responsible for.
        // They are the one paying it, so they need to be able to see it.
        if (! $equbMembership->isPayableBy($member->id)) {
            return response()->json(['status' => 'error', 'message' => 'Forbidden.'], 403);
        }

        $equbMembership->load(['equbGroup.package', 'member.user', 'sponsor.user', 'payments']);

        return response()->json([
            'status' => 'success',
            'data'   => new EqubMembershipResource($equbMembership),
        ]);
    }

    /**
     * The members of this place's group, without names.
     *
     * For privacy every seat is shown only as "Member 1", "Member 2"… with the
     * caller's own seat(s) marked. A Group Equb lists every seat it was set up
     * for (its "Members needed"), joined or not, so nobody can tell how many
     * people have actually joined; company seats look like any other.
     *
     * @response {"status":"success","data":{"group_name":"Abebe's circle","total":3,"members":[{"position":1,"is_you":false,"is_yours":false},{"position":2,"is_you":true,"is_yours":true},{"position":3,"is_you":false,"is_yours":false}]}}
     */
    public function roster(Request $request, EqubMembership $equbMembership): JsonResponse
    {
        $member = $request->user()?->member;
        if (! $member) {
            return response()->json(['status' => 'error', 'message' => 'Member profile not found.'], 404);
        }

        if (! $equbMembership->isPayableBy($member->id)) {
            return response()->json(['status' => 'error', 'message' => 'Forbidden.'], 403);
        }

        $group = $equbMembership->equbGroup;
        if (! $group) {
            return response()->json(['status' => 'error', 'message' => 'Equb group not found.'], 404);
        }

        // Seat order is join order, so a member's number never changes.
        $seats = EqubMembership::query()
            ->where('equb_group_id', $group->id)
            ->whereIn('status', [\App\Enums\EqubMembershipStatus::Active, \App\Enums\EqubMembershipStatus::Completed])
            ->orderBy('join_date')
            ->orderBy('id')
            ->get(['id', 'member_id', 'sponsor_member_id']);

        // Group Equbs and the member groups of an Equb (Raha Daily 1, 2…) list
        // every seat they were set up for, joined or not.
        $total = ($group->isMemberCreated() || $group->isCircle())
            ? max((int) ($group->max_members ?? 0), $seats->count())
            : $seats->count();

        $members = [];
        for ($i = 0; $i < $total; $i++) {
            $seat = $seats[$i] ?? null;
            $members[] = [
                'position' => $i + 1,
                'is_you' => $seat !== null && (int) $seat->member_id === (int) $member->id,
                // A place the caller pays for under "My Responsibility People".
                'is_yours' => $seat !== null && $seat->isPayableBy($member->id),
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'group_name' => $group->name,
                'total' => $total,
                'members' => $members,
            ],
        ]);
    }

    /**
     * Join an Equb group (create membership).
     * After joining, subscribe the device's FCM token to the group draw topic
     * so the member automatically receives draw push notifications.
     */
    public function store(JoinEqubRequest $request): JsonResponse
    {
        $member = $request->user()?->member;
        if (! $member) {
            return response()->json(['status' => 'error', 'message' => 'Member profile not found.'], 404);
        }

        $service = app(EqubMembershipService::class);
        $groupId = (int) $request->input('equb_group_id');
        $result  = $service->joinEqub($member->id, $groupId);

        if (! $result['success']) {
            return response()->json(['status' => 'error', 'message' => $result['message']], 422);
        }

        // Subscribe the device to the group's FCM draw topic (equb_group_{id})
        $fcmToken = $request->user()?->fcm_token;
        if ($fcmToken) {
            $topic = FcmService::equbGroupTopic($groupId);
            app(FcmService::class)->subscribeToTopic($fcmToken, $topic);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'You have joined the Equb successfully.',
            'data'    => new EqubMembershipResource($result['membership']),
        ], 201);
    }

    /**
     * Leave an Equb group.
     *
     * With nothing paid the member leaves at once. With contributions paid
     * (and no win) a leave request is created and waits for an admin; the
     * response then has `pending: true` and the refund figures. A member who
     * has won cannot leave.
     */
    public function leave(Request $request, EqubMembership $equbMembership): JsonResponse
    {
        $member = $request->user()?->member;
        if (! $member) {
            return response()->json(['status' => 'error', 'message' => 'Member profile not found.'], 404);
        }

        // Authorize: membership must belong to the current authenticated member
        //
        // Deliberately member_id and not isPayableBy(): a place held for
        // someone else is not "left", it is removed by the sponsor through
        // the group's responsibility endpoint, which carries the right
        // permission checks and the right wording.
        if ((int) $equbMembership->member_id !== (int) $member->id) {
            return response()->json([
                'status' => 'error',
                'message' => $equbMembership->isResponsibilitySeat()
                    ? 'Remove this person from the Equb group instead.'
                    : 'Forbidden.',
            ], 403);
        }

        // Nothing paid: leaves straight away. Paid but not won: a leave
        // request is opened for an admin to approve, and the refund is what
        // they paid less the company fee. Won: refused. See EqubLeaveService.
        $result = app(EqubLeaveService::class)->request(
            $equbMembership,
            $request->input('reason')
        );

        if (! $result['success']) {
            return response()->json(['status' => 'error', 'message' => $result['message']], 422);
        }

        return response()->json([
            'status'  => 'success',
            'message' => $result['message'],
            'pending' => (bool) ($result['pending'] ?? false),
            'leave_request' => isset($result['request']) ? $result['request']->toApiArray() : null,
        ]);
    }
}
