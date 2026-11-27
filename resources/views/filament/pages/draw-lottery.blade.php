@php
    $money = fn ($v) => number_format((float) $v, 2);
    $equb = $board['equb'];
    $totals = $board['totals'];
@endphp

<x-filament-panels::page>
    <style>
        .nd { --nd-card:#fff; --nd-border:#e5e7eb; --nd-muted:#6b7280; --nd-text:#111827; --nd-soft:#f9fafb;
              --nd-amber:#f59e0b; --nd-amber-soft:#fffbeb; --nd-green:#059669; --nd-green-soft:#ecfdf5;
              --nd-red:#dc2626; --nd-red-soft:#fef2f2; --nd-blue:#2563eb; --nd-blue-soft:#eff6ff;
              color:var(--nd-text); display:flex; flex-direction:column; gap:20px; }
        .dark .nd { --nd-card:#18181b; --nd-border:rgba(255,255,255,.1); --nd-muted:#a1a1aa; --nd-text:#f4f4f5; --nd-soft:rgba(255,255,255,.04);
              --nd-amber-soft:rgba(245,158,11,.12); --nd-green-soft:rgba(5,150,105,.14); --nd-red-soft:rgba(220,38,38,.14); --nd-blue-soft:rgba(37,99,235,.15); }
        .nd-card { background:var(--nd-card); border:1px solid var(--nd-border); border-radius:16px; padding:20px; }
        .nd-step { display:flex; align-items:center; gap:10px; font-weight:700; font-size:15px; margin-bottom:14px; }
        .nd-step b { width:26px; height:26px; border-radius:999px; background:var(--nd-amber); color:#fff; display:inline-flex; align-items:center; justify-content:center; font-size:13px; }
        .nd-row { display:flex; flex-wrap:wrap; gap:16px; align-items:flex-end; }
        .nd-field { display:flex; flex-direction:column; gap:6px; min-width:260px; flex:1; }
        .nd-label { font-size:12px; font-weight:600; color:var(--nd-muted); text-transform:uppercase; letter-spacing:.04em; }
        .nd-input, .nd-select { width:100%; border:1px solid var(--nd-border); background:var(--nd-soft); color:var(--nd-text); border-radius:10px; padding:10px 12px; font-size:15px; }
        .nd-input:focus, .nd-select:focus { outline:2px solid var(--nd-amber); outline-offset:1px; }
        .nd-chips { display:flex; flex-wrap:wrap; gap:8px; }
        .nd-chip { display:inline-flex; gap:6px; align-items:center; padding:6px 10px; border-radius:999px; background:var(--nd-soft); border:1px solid var(--nd-border); font-size:13px; }
        .nd-chip strong { font-variant-numeric:tabular-nums; }
        .nd-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:14px; }
        .nd-stat { background:var(--nd-card); border:1px solid var(--nd-border); border-radius:16px; padding:16px; }
        .nd-stat p:first-child { font-size:12px; color:var(--nd-muted); font-weight:600; text-transform:uppercase; letter-spacing:.04em; }
        .nd-stat .v { font-size:24px; font-weight:800; margin-top:6px; font-variant-numeric:tabular-nums; }
        .nd-stat .s { font-size:12px; color:var(--nd-muted); margin-top:4px; }
        .nd-stat.amber { background:var(--nd-amber-soft); } .nd-stat.green { background:var(--nd-green-soft); } .nd-stat.blue { background:var(--nd-blue-soft); } .nd-stat.red { background:var(--nd-red-soft); }
        .nd-seg { display:inline-flex; background:var(--nd-soft); border:1px solid var(--nd-border); border-radius:12px; padding:4px; gap:4px; }
        .nd-seg label { cursor:pointer; padding:9px 16px; border-radius:9px; font-weight:600; font-size:14px; color:var(--nd-muted); }
        .nd-seg input { display:none; }
        .nd-seg label.on { background:var(--nd-card); color:var(--nd-text); box-shadow:0 1px 3px rgba(0,0,0,.12); }
        .nd-help { font-size:13px; color:var(--nd-muted); margin-top:8px; line-height:1.5; }
        .nd-tablewrap { overflow-x:auto; border:1px solid var(--nd-border); border-radius:16px; background:var(--nd-card); }
        .nd-table { width:100%; border-collapse:collapse; font-size:14px; }
        .nd-table th { text-align:left; font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:var(--nd-muted); padding:12px 14px; background:var(--nd-soft); border-bottom:1px solid var(--nd-border); white-space:nowrap; }
        .nd-table td { padding:12px 14px; border-bottom:1px solid var(--nd-border); vertical-align:middle; }
        .nd-table tr:last-child td { border-bottom:0; }
        .nd-table tr.held td { opacity:.72; }
        .nd-table tr.picked td { background:var(--nd-amber-soft); }
        .nd-table tr.clickable { cursor:pointer; }
        .nd-num { font-variant-numeric:tabular-nums; white-space:nowrap; text-align:right; }
        .nd-name { font-weight:700; } .nd-sub { font-size:12px; color:var(--nd-muted); margin-top:2px; }
        .nd-seats { display:flex; height:8px; width:120px; border-radius:99px; overflow:hidden; background:var(--nd-border); margin-top:6px; }
        .nd-seats i { display:block; height:100%; }
        .nd-odds { display:flex; align-items:center; gap:8px; justify-content:flex-end; }
        .nd-odds .bar { width:70px; height:6px; border-radius:99px; background:var(--nd-border); overflow:hidden; }
        .nd-odds .bar i { display:block; height:100%; background:var(--nd-amber); }
        .nd-badge { display:inline-flex; align-items:center; gap:4px; padding:3px 9px; border-radius:999px; font-size:12px; font-weight:700; white-space:nowrap; }
        .nd-badge.ok { background:var(--nd-green-soft); color:var(--nd-green); }
        .nd-badge.no { background:var(--nd-red-soft); color:var(--nd-red); }
        .nd-badge.co { background:var(--nd-amber-soft); color:#b45309; }
        .dark .nd-badge.co { color:#fbbf24; }
        .nd-reason { font-size:12px; color:var(--nd-red); margin-top:4px; max-width:260px; }
        .nd-check { width:18px; height:18px; accent-color:var(--nd-amber); }
        .nd-bar { position:sticky; bottom:12px; z-index:20; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:16px;
                  background:var(--nd-card); border:1px solid var(--nd-border); border-radius:18px; padding:14px 18px; box-shadow:0 10px 30px rgba(0,0,0,.12); }
        .nd-bar .sum { font-size:14px; color:var(--nd-muted); } .nd-bar .sum strong { color:var(--nd-text); }
        .nd-result { border-radius:18px; padding:20px; background:linear-gradient(135deg,#065f46,#059669); color:#fff; display:flex; flex-wrap:wrap; gap:16px; justify-content:space-between; align-items:center; }
        .nd-result h3 { font-size:20px; font-weight:800; } .nd-result p { opacity:.9; font-size:14px; }
        .nd-result a { background:#fff; color:#065f46; font-weight:700; border-radius:10px; padding:10px 14px; font-size:14px; }
        .nd-empty { text-align:center; padding:48px 16px; color:var(--nd-muted); }
        .nd-toolbar { display:flex; flex-wrap:wrap; gap:12px; align-items:center; justify-content:space-between; margin-bottom:12px; }
        .nd-legend { display:flex; gap:14px; font-size:12px; color:var(--nd-muted); align-items:center; }
        .nd-legend i { display:inline-block; width:10px; height:10px; border-radius:3px; margin-right:5px; vertical-align:-1px; }
    </style>

    <div class="nd">
        {{-- The round just run --}}
        @if ($lastResult)
            <div class="nd-result">
                <div>
                    <h3>🎉 {{ __('filament.draw_lottery.result_heading', ['round' => $lastResult['round']]) }}</h3>
                    <p>
                        {{ collect($lastResult['winners'])->map(fn ($w) => $w['name'].' ('.$w['seats'].')')->implode(' · ') }}
                        — {{ __('filament.lottery.done', ['count' => $lastResult['members_won']]) }}
                    </p>
                </div>
                <a href="{{ $lastResult['url'] }}">{{ __('filament.draw_lottery.view_round') }} →</a>
            </div>
        @endif

        {{-- 1. Choose the Equb --}}
        <div class="nd-card">
            <div class="nd-step"><b>1</b> {{ __('filament.draw_lottery.step_equb') }}</div>
            <div class="nd-row">
                <div class="nd-field" style="max-width:560px">
                    <span class="nd-label">{{ __('filament.lottery.equb_group') }}</span>
                    <select class="nd-select" wire:model.live="equbId">
                        <option value="">{{ __('filament.draw_lottery.choose_equb') }}</option>
                        @foreach ($options as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($equb)
                    <div class="nd-chips">
                        <span class="nd-chip">{{ __('filament.lottery.per_person') }} <strong>{{ $money($board['per_person']) }} ETB</strong></span>
                        <span class="nd-chip">{{ __('filament.draw_lottery.rounds') }} <strong>{{ $board['rounds'] }}</strong></span>
                        <span class="nd-chip">{{ __('filament.draw_lottery.next_round') }} <strong>#{{ $board['round_number'] }}</strong></span>
                        <span class="nd-chip">{{ __('filament.draw_lottery.already_won') }} <strong>{{ $board['won']->count() }}</strong></span>
                    </div>
                @endif
            </div>
            <p class="nd-help">{{ __('filament.lottery.equb_group_helper') }}</p>
        </div>

        @if (! $equb)
            <div class="nd-card nd-empty">
                <x-filament::icon icon="heroicon-o-ticket" style="width:40px;height:40px;margin:0 auto 10px;opacity:.5" />
                {{ __('filament.draw_lottery.pick_equb_first') }}
            </div>
        @else
            {{-- The pool in numbers --}}
            <div class="nd-stats">
                <div class="nd-stat">
                    <p>{{ __('filament.lottery.groups_waiting') }}</p>
                    <p class="v">{{ $totals['eligible_groups'] }}</p>
                    <p class="s">{{ __('filament.draw_lottery.held_count', ['count' => $totals['held_groups']]) }}</p>
                </div>
                <div class="nd-stat blue">
                    <p>{{ __('filament.draw_lottery.member_seats') }}</p>
                    <p class="v">{{ $totals['member_seats'] }}</p>
                    <p class="s">{{ __('filament.draw_lottery.member_seats_hint') }}</p>
                </div>
                <div class="nd-stat amber">
                    <p>{{ __('filament.draw_lottery.company_seats') }}</p>
                    <p class="v">{{ $totals['company_seats'] }}</p>
                    <p class="s">{{ __('filament.draw_lottery.company_seats_hint') }}</p>
                </div>
                <div class="nd-stat">
                    <p>{{ __('filament.draw_lottery.paid_in') }}</p>
                    <p class="v">{{ $money($totals['paid_in']) }}</p>
                    <p class="s">ETB · {{ __('filament.draw_lottery.paid_in_hint') }}</p>
                </div>
                <div class="nd-stat amber">
                    <p>{{ __('filament.draw_lottery.company_fund') }}</p>
                    <p class="v">{{ $money($totals['company_fund']) }}</p>
                    <p class="s">ETB · {{ __('filament.draw_lottery.company_fund_hint') }}</p>
                </div>
                <div class="nd-stat green">
                    <p>{{ __('filament.draw_lottery.members_win') }}</p>
                    <p class="v">{{ $money($totals['members_win']) }}</p>
                    <p class="s">ETB · {{ __('filament.draw_lottery.members_win_hint') }}</p>
                </div>
            </div>

            {{-- 2. How winners are picked --}}
            <div class="nd-card">
                <div class="nd-step"><b>2</b> {{ __('filament.lottery.mode') }}</div>
                <div class="nd-row" style="align-items:flex-start">
                    <div>
                        <div class="nd-seg">
                            <label class="{{ $mode === 'automatic' ? 'on' : '' }}">
                                <input type="radio" value="automatic" wire:model.live="mode"> ⚡ {{ __('filament.draw_lottery.mode_auto_short') }}
                            </label>
                            <label class="{{ $mode === 'manual' ? 'on' : '' }}">
                                <input type="radio" value="manual" wire:model.live="mode"> ✋ {{ __('filament.draw_lottery.mode_manual_short') }}
                            </label>
                        </div>
                        <p class="nd-help" style="max-width:520px">
                            {{ $mode === 'automatic' ? __('filament.lottery.mode_automatic_description') : __('filament.lottery.mode_manual_description') }}
                        </p>
                    </div>

                    @if ($mode === 'automatic')
                        <div class="nd-field" style="max-width:320px">
                            <span class="nd-label">{{ __('filament.lottery.target_members') }}</span>
                            <input class="nd-input" type="number" min="1" wire:model.live.debounce.400ms="target" placeholder="e.g. 7">
                            <p class="nd-help" style="margin-top:0">{{ __('filament.lottery.target_helper') }}</p>
                        </div>
                    @else
                        <div class="nd-chips" style="align-self:center">
                            <span class="nd-chip">{{ __('filament.draw_lottery.picked_groups') }} <strong>{{ count($selectedIds) }}</strong></span>
                            <span class="nd-chip">{{ __('filament.draw_lottery.picked_seats') }} <strong>{{ $pickedSeats }}</strong></span>
                            <span class="nd-chip">{{ __('filament.draw_lottery.members_win') }} <strong>{{ $money($pickedMembersWin) }} ETB</strong></span>
                        </div>
                    @endif
                </div>
            </div>

            {{-- 3. The groups --}}
            <div>
                <div class="nd-toolbar">
                    <div class="nd-step" style="margin:0"><b>3</b> {{ __('filament.draw_lottery.step_groups') }}</div>
                    <div class="nd-row" style="gap:12px; align-items:center">
                        <div class="nd-legend">
                            <span><i style="background:#2563eb"></i>{{ __('filament.draw_lottery.legend_members') }}</span>
                            <span><i style="background:#f59e0b"></i>{{ __('filament.draw_lottery.legend_company') }}</span>
                        </div>
                        <label class="nd-chip" style="cursor:pointer">
                            <input type="checkbox" class="nd-check" wire:model.live="showHeld"> {{ __('filament.draw_lottery.show_held') }}
                        </label>
                        <input class="nd-input" style="width:220px" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('filament.draw_lottery.search') }}">
                    </div>
                </div>

                <div class="nd-tablewrap">
                    <table class="nd-table">
                        <thead>
                            <tr>
                                @if ($mode === 'manual')<th></th>@endif
                                <th>{{ __('filament.draw_lottery.col_group') }}</th>
                                <th>{{ __('filament.draw_lottery.col_seats') }}</th>
                                <th class="nd-num">{{ __('filament.draw_lottery.paid_in') }}</th>
                                <th class="nd-num">{{ __('filament.draw_lottery.company_fund') }}</th>
                                <th class="nd-num">{{ __('filament.draw_lottery.col_pot') }}</th>
                                <th class="nd-num">{{ __('filament.draw_lottery.members_win') }}</th>
                                <th class="nd-num">{{ __('filament.draw_lottery.col_odds') }}</th>
                                <th>{{ __('filament.draw_lottery.col_status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($rows as $row)
                                @php
                                    $picked = in_array($row['id'], $selectedIds, true);
                                    $canPick = $mode === 'manual' && $row['eligible'];
                                    $total = max(1, $row['target'] ?? $row['head_count']);
                                @endphp
                                <tr wire:key="g-{{ $row['id'] }}"
                                    class="{{ $row['eligible'] ? '' : 'held' }} {{ $picked ? 'picked' : '' }} {{ $canPick ? 'clickable' : '' }}"
                                    @if ($canPick) wire:click="toggleGroup({{ $row['id'] }})" @endif>
                                    @if ($mode === 'manual')
                                        <td>
                                            <input type="checkbox" class="nd-check" @checked($picked) @disabled(! $row['eligible']) onclick="event.stopPropagation()" wire:click="toggleGroup({{ $row['id'] }})">
                                        </td>
                                    @endif
                                    <td>
                                        <div class="nd-name">{{ $row['name'] }}</div>
                                        <div class="nd-sub">{{ $row['owner'] }}</div>
                                    </td>
                                    <td>
                                        <div style="font-weight:600; font-variant-numeric:tabular-nums">
                                            {{ $row['member_seats'] }}
                                            @if ($row['company_seats'] > 0)
                                                + <span class="nd-badge co">{{ $row['company_seats'] }} {{ __('filament.company_seats.company_short') }}</span>
                                            @endif
                                            @if ($row['target'])
                                                <span class="nd-sub" style="display:inline">/ {{ $row['target'] }}</span>
                                            @endif
                                        </div>
                                        <div class="nd-seats">
                                            <i style="width:{{ $row['member_seats'] / $total * 100 }}%; background:#2563eb"></i>
                                            <i style="width:{{ $row['company_seats'] / $total * 100 }}%; background:#f59e0b"></i>
                                        </div>
                                    </td>
                                    <td class="nd-num">{{ $money($row['paid_in']) }}</td>
                                    <td class="nd-num">{{ $row['company_fund'] > 0 ? $money($row['company_fund']) : '—' }}</td>
                                    <td class="nd-num" style="font-weight:700">{{ $money($row['pot']) }}</td>
                                    <td class="nd-num">
                                        <div style="font-weight:700; color:var(--nd-green)">{{ $money($row['members_win']) }}</div>
                                        <div class="nd-sub">{{ $money($row['per_member_win']) }} / {{ __('filament.draw_lottery.per_member') }}</div>
                                    </td>
                                    <td class="nd-num">
                                        @if ($row['eligible'])
                                            <div class="nd-odds">
                                                <span class="bar"><i style="width:{{ min(100, $row['odds']) }}%"></i></span>
                                                <strong>{{ number_format($row['odds'], 1) }}%</strong>
                                            </div>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>
                                        @if ($row['eligible'])
                                            <span class="nd-badge ok">✓ {{ __('filament.draw_lottery.in_draw') }}</span>
                                        @else
                                            <span class="nd-badge no">{{ __('filament.lottery.held_back') }}</span>
                                            <div class="nd-reason">{{ $row['reason'] }}@if ($row['blockers']) — {{ $row['blockers'] }}@endif</div>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="nd-empty">{{ __('filament.lottery.no_pool') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            @if ($board['won']->isNotEmpty())
                <div class="nd-card">
                    <div class="nd-step" style="margin-bottom:10px">🏆 {{ __('filament.draw_lottery.already_won') }}</div>
                    <div class="nd-chips">
                        @foreach ($board['won'] as $w)
                            <span class="nd-chip">{{ $w['name'] }} <strong>{{ $w['seats'] }}</strong>
                                <span class="nd-sub" style="margin:0">{{ $w['won_at']?->format('d M Y') }}</span></span>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Run --}}
            <div class="nd-bar">
                <div class="sum">
                    @if ($mode === 'automatic')
                        {!! __('filament.draw_lottery.bar_automatic', ['target' => '<strong>'.((int) $target ?: '—').'</strong>', 'groups' => '<strong>'.$totals['eligible_groups'].'</strong>']) !!}
                    @else
                        {!! __('filament.draw_lottery.bar_manual', ['groups' => '<strong>'.count($selectedIds).'</strong>', 'seats' => '<strong>'.$pickedSeats.'</strong>']) !!}
                    @endif
                    <div class="nd-sub">{{ __('filament.lottery.modal_description') }}</div>
                </div>
                <div>{{ $this->runDrawAction }}</div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
