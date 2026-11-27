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

    protected function authorizeDraw(): void
    {
        abort_unless(DrawLottery::canAccess(), 403);
    }
}
