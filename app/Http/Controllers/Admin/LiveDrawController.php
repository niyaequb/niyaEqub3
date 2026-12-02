<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Pages\DrawLottery;
use App\Http\Controllers\Controller;
use App\Models\EqubGroup;
use App\Services\Equb\DrawBoardService;
use App\Services\GroupEqubLotteryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Live Draw — a full-screen spinning wheel for running a round in front of an
 * audience (a TikTok or other social-media live stream).
 *
 * The wheel shows every Group Equb in the pool, each slice sized by its real
 * chance of winning. Pressing Spin runs the round on the server through the
 * same GroupEqubLotteryService::draw() the Draw Lottery page uses (automatic
 * mode), and the wheel then reveals the winning groups one by one. The result
 * is decided and recorded by the server before the animation starts; the
 * wheel only shows it.
 */
class LiveDrawController extends Controller
{
    public function __construct(
        protected DrawBoardService $board,
    ) {}

    public function show(Request $request): View
    {
        $this->authorizeDraw();

        $equb = (int) $request->query('equb', 0);

        return view('admin.live-draw', [
            'options' => $this->board->equbOptions(),
            'initialEqub' => $equb > 0 ? $equb : null,
            'backUrl' => DrawLottery::getUrl(panel: 'admin'),
        ]);
    }

    public function pool(Request $request): JsonResponse
    {
        $this->authorizeDraw();

        $equbId = (int) $request->query('equb', 0);
        $board = $this->board->board($equbId ?: null);
        $parent = $board['equb'];

        return response()->json([
            'equb' => $parent ? [
                'id' => $parent->id,
                'name' => $parent->name,
                'per_person' => $board['per_person'],
                'rounds' => $board['rounds'],
                'round_number' => $board['round_number'],
            ] : null,
            'totals' => $board['totals'],
            'groups' => $board['rows']
                ->where('eligible', true)
                ->values()
                ->map(fn (array $r): array => [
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
                ->all(),
            // Groups held back from this round and why, so an empty wheel
            // explains itself instead of just looking broken.
            'held' => $board['rows']
                ->where('eligible', false)
                ->values()
                ->map(fn (array $r): array => [
                    'name' => $r['name'],
                    'reason' => trim(($r['reason'] ?? '').($r['blockers'] ? ' — '.$r['blockers'] : '')),
                ])
                ->all(),
            'won_count' => $board['won']->count(),
        ]);
    }

    public function spin(Request $request): JsonResponse
    {
        $this->authorizeDraw();

        $data = $request->validate([
            'equb_group_id' => ['required', 'integer'],
            'target' => ['required', 'integer', 'min:1', 'max:10000'],
        ]);

        $parent = EqubGroup::whereNull('owner_member_id')->find($data['equb_group_id']);

        if (! $parent) {
            return response()->json(['success' => false, 'message' => __('filament.lottery.group_missing')], 422);
        }

        // A double press of the spin button arriving twice.
        $lastDraw = $parent->draws()->latest('draw_date')->first();

        if ($lastDraw && $lastDraw->draw_date?->gt(now()->subSeconds(10))) {
            return response()->json(['success' => false, 'message' => __('filament.lottery.already_running')], 429);
        }

        $result = app(GroupEqubLotteryService::class)->draw(
            $parent,
            (int) $data['target'],
            [],
            Auth::id(),
        );

        if (! $result['success']) {
            return response()->json(['success' => false, 'message' => $result['message'] ?? __('filament.lottery.not_run')], 422);
        }

        return response()->json([
            'success' => true,
            'draw_id' => $result['draw']->id,
            'round' => $result['draw']->round_number,
            'members_won' => $result['members_won'],
            'winners' => $result['winners']->map(fn (EqubGroup $g): array => [
                'id' => $g->id,
                'name' => $g->name,
                'seats' => (int) $g->head_count,
                'owner' => $g->owner?->full_name,
            ])->values(),
        ]);
    }

    // ------------------------------------------------------------------
    // Live in the mobile app
    //
    // "Activate live" opens a LiveDrawSession for the chosen Equb. From then
    // on the page reports every move of the wheel here, and members of the
    // groups on the wheel watch the same wheel in the app. A spin is
    // scheduled LEAD_MS ahead and the host's wheel waits for that moment too,
    // so the host's screen and every phone start spinning together.
    // ------------------------------------------------------------------

    public function liveStart(Request $request): JsonResponse
    {
        $this->authorizeDraw();

        $data = $request->validate([
            'equb_group_id' => ['required', 'integer'],
            'groups' => ['array', 'max:500'],
            'groups.*.id' => ['required', 'integer'],
            'groups.*.seats' => ['nullable', 'integer'],
            'groups.*.name' => ['nullable', 'string', 'max:255'],
        ]);

        $parent = EqubGroup::find($data['equb_group_id']);
        if (! $parent) {
            return response()->json(['success' => false, 'message' => __('filament.lottery.group_missing')], 422);
        }

        // One live session per Equb at a time.
        \App\Models\LiveDrawSession::query()
            ->where('equb_group_id', $parent->id)
            ->where('status', 'live')
            ->update(['status' => 'ended', 'ended_at' => now()]);

        $groups = [];
        foreach (array_values($data['groups'] ?? []) as $i => $g) {
            $groups[(string) $g['id']] = [
                'n' => $i + 1,
                'name' => $g['name'] ?? null,
                'seats' => (int) ($g['seats'] ?? 1),
            ];
        }

        $session = \App\Models\LiveDrawSession::create([
            'equb_group_id' => $parent->id,
            'equb_name' => $parent->name,
            'round_number' => (int) ($parent->draws()->max('round_number') ?? 0) + 1,
            'status' => 'live',
            'groups' => $groups,
            'group_ids' => array_map('intval', array_keys($groups)),
            'state' => ['phase' => 'waiting', 'slices' => [], 'spin' => null, 'winners' => []],
            'seq' => 1,
            'started_by' => Auth::id(),
            'last_event_at' => now(),
        ]);

        // (The Activity log records the new session by itself.)

        // Tell the members, after the response so the host is not kept waiting.
        $groupIds = $session->group_ids;
        $sessionId = $session->id;
        $name = $parent->name;
        dispatch(function () use ($groupIds, $sessionId, $name): void {
            $userIds = \App\Models\EqubMembership::query()
                ->whereIn('equb_group_id', $groupIds)
                ->where('status', 'active')
                ->get(['member_id', 'sponsor_member_id'])
                ->flatMap(fn ($m) => array_filter([$m->member_id, $m->sponsor_member_id]))
                ->unique()
                ->pipe(fn ($ids) => \App\Models\Member::whereIn('id', $ids)->pluck('user_id'))
                ->filter()
                ->unique();

            $fcm = app(\App\Services\FcmService::class);
            foreach ($userIds as $userId) {
                rescue(fn () => $fcm->sendToUser(
                    (int) $userId,
                    ['type' => 'live_draw', 'session_id' => (string) $sessionId],
                    'Live draw is starting now',
                    'Watch the '.$name.' wheel spin live in the Niya app and see who wins.'
                ), null, false);
            }
        })->afterResponse();

        return response()->json([
            'success' => true,
            'session' => ['id' => $session->id, 'seq' => $session->seq],
            'server_now_ms' => \App\Models\LiveDrawSession::nowMs(),
        ]);
    }

    public function liveEvent(Request $request, \App\Models\LiveDrawSession $session): JsonResponse
    {
        $this->authorizeDraw();

        if ($session->status !== 'live') {
            return response()->json(['success' => false, 'message' => 'This live session has ended.'], 409);
        }

        $data = $request->validate([
            'type' => ['required', 'in:idle,drawing,spin,winner'],
            'slices' => ['nullable', 'array', 'max:500'],
            'slices.*.id' => ['required', 'integer'],
            'slices.*.start' => ['required', 'numeric', 'min:0', 'max:1'],
            'slices.*.end' => ['required', 'numeric', 'min:0', 'max:1'],
            'slices.*.color' => ['nullable', 'string', 'max:20'],
            'group_id' => ['nullable', 'integer'],
            'stop' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'duration' => ['nullable', 'integer', 'min:1000', 'max:20000'],
            'index' => ['nullable', 'integer', 'min:0'],
            'total' => ['nullable', 'integer', 'min:1'],
            'target' => ['nullable', 'integer', 'min:1'],
        ]);

        $state = $session->state ?? [];
        $leadMs = 0;

        if (array_key_exists('slices', $data) && $data['slices'] !== null) {
            $session->ensureGroups(array_column($data['slices'], 'id'));
            $state['slices'] = array_map(fn (array $s): array => [
                'id' => (int) $s['id'],
                'start' => round((float) $s['start'], 6),
                'end' => round((float) $s['end'], 6),
                'color' => $s['color'] ?? null,
            ], $data['slices']);
        }

        switch ($data['type']) {
            case 'idle':
                $state['phase'] = 'waiting';
                $state['spin'] = null;
                break;

            case 'drawing':
                $state['phase'] = 'drawing';
                $state['target'] = $data['target'] ?? null;
                $state['spin'] = null;
                break;

            case 'spin':
                if (empty($data['group_id']) || ! isset($data['stop'])) {
                    return response()->json(['success' => false, 'message' => 'group_id and stop are required.'], 422);
                }
                $session->ensureGroups([(int) $data['group_id']]);
                $leadMs = \App\Models\LiveDrawSession::LEAD_MS;
                $state['phase'] = 'spinning';
                $state['spin'] = [
                    'group_id' => (int) $data['group_id'],
                    'stop' => (float) $data['stop'],
                    'duration_ms' => (int) ($data['duration'] ?? 7000),
                    'starts_at_ms' => \App\Models\LiveDrawSession::nowMs() + $leadMs,
                    'index' => (int) ($data['index'] ?? 0),
                    'total' => (int) ($data['total'] ?? 1),
                ];
                break;

            case 'winner':
                $gid = (int) ($data['group_id'] ?? ($state['spin']['group_id'] ?? 0));
                if ($gid > 0) {
                    $winners = $state['winners'] ?? [];
                    if (! collect($winners)->contains('group_id', $gid)) {
                        $winners[] = ['group_id' => $gid, 'at_ms' => \App\Models\LiveDrawSession::nowMs()];
                    }
                    $state['winners'] = $winners;
                }
                $state['phase'] = 'revealed';
                break;
        }

        $session->state = $state;
        $session->seq = $session->seq + 1;
        $session->last_event_at = now();
        \App\Support\Audit\ActivityLogger::quietly(fn () => $session->save());

        return response()->json([
            'success' => true,
            'seq' => $session->seq,
            'starts_in_ms' => $leadMs,
            'viewers' => $session->viewerCount(),
        ]);
    }

    public function liveEnd(\App\Models\LiveDrawSession $session): JsonResponse
    {
        $this->authorizeDraw();

        $state = $session->state ?? [];
        $state['phase'] = 'ended';
        $state['spin'] = null;

        \App\Support\Audit\ActivityLogger::quietly(fn () => $session->update([
            'status' => 'ended',
            'ended_at' => now(),
            'state' => $state,
            'seq' => $session->seq + 1,
            'last_event_at' => now(),
        ]));

        return response()->json(['success' => true]);
    }

    public function liveStatus(\App\Models\LiveDrawSession $session): JsonResponse
    {
        $this->authorizeDraw();

        return response()->json([
            'live' => $session->isLive(),
            'viewers' => $session->viewerCount(),
        ]);
    }

    protected function authorizeDraw(): void
    {
        abort_unless(DrawLottery::canAccess(), 403);
    }
}
