<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * One live draw shown in the mobile app. See the create migration.
 */
class LiveDrawSession extends Model
{
    /** A session nobody has touched for this long is treated as over. */
    public const IDLE_MINUTES = 45;

    /** How far ahead a spin is scheduled, so every phone starts together. */
    public const LEAD_MS = 2500;

    protected $fillable = [
        'equb_group_id',
        'equb_name',
        'round_number',
        'status',
        'groups',
        'group_ids',
        'state',
        'seq',
        'started_by',
        'last_event_at',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'groups' => 'array',
            'group_ids' => 'array',
            'state' => 'array',
            'seq' => 'integer',
            'round_number' => 'integer',
            'last_event_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function equbGroup(): BelongsTo
    {
        return $this->belongsTo(EqubGroup::class);
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', 'live')
            ->where('last_event_at', '>=', now()->subMinutes(self::IDLE_MINUTES));
    }

    public function isLive(): bool
    {
        return $this->status === 'live'
            && $this->last_event_at
            && $this->last_event_at->gte(now()->subMinutes(self::IDLE_MINUTES));
    }

    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /** Make sure every group id has a label ("Member 3" / "Group 3"). */
    public function ensureGroups(array $ids): void
    {
        $groups = $this->groups ?? [];
        $missing = array_values(array_diff(array_map('intval', $ids), array_map('intval', array_keys($groups))));

        if ($missing && $this->isMemberMode()) {
            // Member mode: ids are memberships; they only need a number.
            $next = count($groups) + 1;
            foreach ($missing as $id) {
                $groups[(string) $id] = ['n' => $next++, 'name' => null, 'seats' => 1];
            }
            $this->groups = $groups;
            $this->group_ids = array_values(array_unique(array_merge($this->group_ids ?? [], array_map('intval', $ids))));

            return;
        }

        if ($missing) {
            $next = count($groups) + 1;
            foreach (EqubGroup::query()->whereIn('id', $missing)->get() as $g) {
                $groups[(string) $g->id] = [
                    'n' => $next++,
                    'name' => $g->name,
                    'seats' => (int) ($g->head_count ?? 0),
                ];
            }
            $this->groups = $groups;
            $this->group_ids = array_values(array_unique(array_merge($this->group_ids ?? [], array_map('intval', $ids))));
        }
    }

    /** Wheel of individual members (ids are membership ids) rather than Group Equbs. */
    public function isMemberMode(): bool
    {
        return (($this->state ?? [])['mode'] ?? 'groups') === 'members';
    }

    /** The label a phone shows for a group. Never the real name. */
    public function labelFor(int $groupId): string
    {
        $meta = ($this->groups ?? [])[(string) $groupId] ?? null;
        $n = $meta['n'] ?? $groupId;
        $seats = (int) ($meta['seats'] ?? 1);

        return $seats > 1 ? "Group {$n}" : "Member {$n}";
    }

    /** Record that [$userId] is watching; returns how many are. */
    public function touchViewer(int $userId): int
    {
        $key = "live_draw:{$this->id}:viewers";
        $viewers = Cache::get($key, []);
        $now = time();
        $viewers[$userId] = $now;
        $viewers = array_filter($viewers, fn (int $t): bool => $t >= $now - 15);
        Cache::put($key, $viewers, now()->addMinutes(10));

        return count($viewers);
    }

    public function viewerCount(): int
    {
        $now = time();

        return count(array_filter(Cache::get("live_draw:{$this->id}:viewers", []), fn (int $t): bool => $t >= $now - 15));
    }

    /**
     * What one member's phone receives: the state with labels in place of
     * names, their own group(s) marked, and the server clock so the phone can
     * start a spin at the same instant as the host.
     *
     * @param  array<int, int>  $myGroupIds
     * @param  array<int, int>  $myMembershipIds
     */
    public function toMemberPayload(array $myGroupIds, array $myMembershipIds = []): array
    {
        $state = $this->state ?? [];
        $mine = array_flip(array_map('intval', $this->isMemberMode() ? $myMembershipIds : $myGroupIds));
        $groups = $this->groups ?? [];

        $slices = collect($state['slices'] ?? [])->map(function (array $s) use ($mine, $groups): array {
            $id = (int) $s['id'];
            $meta = $groups[(string) $id] ?? [];

            return [
                'id' => $id,
                'label' => $this->labelFor($id),
                'short' => (string) ($meta['n'] ?? ''),
                'seats' => (int) ($meta['seats'] ?? 1),
                'start' => (float) $s['start'],
                'end' => (float) $s['end'],
                'chance' => round(((float) $s['end'] - (float) $s['start']) * 100, 1),
                'color' => $s['color'] ?? '#8c1c35',
                'mine' => isset($mine[$id]),
            ];
        })->values()->all();

        $spin = $state['spin'] ?? null;
        if ($spin) {
            $spin['label'] = $this->labelFor((int) $spin['group_id']);
            $spin['mine'] = isset($mine[(int) $spin['group_id']]);
        }

        $winners = collect($state['winners'] ?? [])->map(fn (array $w): array => [
            'group_id' => (int) $w['group_id'],
            'label' => $this->labelFor((int) $w['group_id']),
            'seats' => (int) (($groups[(string) $w['group_id']] ?? [])['seats'] ?? 1),
            'mine' => isset($mine[(int) $w['group_id']]),
        ])->values()->all();

        return [
            'id' => $this->id,
            'seq' => $this->seq,
            'status' => $this->isLive() ? 'live' : 'ended',
            'equb_name' => $this->equb_name,
            'mode' => $this->isMemberMode() ? 'members' : 'groups',
            'round_number' => $this->round_number,
            'phase' => $state['phase'] ?? 'waiting',
            'target' => $state['target'] ?? null,
            'slices' => $slices,
            'spin' => $spin,
            'winners' => $winners,
            'i_won' => collect($winners)->contains('mine', true),
            'viewers' => $this->viewerCount(),
            'server_now_ms' => self::nowMs(),
        ];
    }
}
