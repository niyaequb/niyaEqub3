<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('filament.live_draw.title') }} · NIYA EKUB</title>
    <style>
        :root {
            --gold: #f5b301; --gold-2: #ffd76a; --gold-ink: #2b1b00;
            --wine: #8c1c35; --wine-2: #c2284f;
            --bg: #0a0710; --panel: rgba(255,255,255,.045); --panel-2: rgba(255,255,255,.07);
            --line: rgba(255,255,255,.09); --ink: #f7f3ea; --muted: #a59fb3; --dim: #6f6880;
            --ok: #22c55e; --live: #ef4444; --radius: 18px;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { height: 100%; }
        body {
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Ethiopic", sans-serif;
            color: var(--ink); overflow: hidden;
            background:
                radial-gradient(900px 600px at 38% 52%, rgba(140,28,53,.28), transparent 70%),
                radial-gradient(700px 500px at 85% 10%, rgba(245,179,1,.06), transparent 70%),
                var(--bg);
        }
        button, select, input { font: inherit; color: inherit; }

        /* ---------- Layout ---------- */
        .app { height: 100vh; display: grid; grid-template-columns: minmax(0,1fr) 380px; gap: 20px; padding: 20px; }
        .stage { display: grid; grid-template-rows: auto minmax(0,1fr) auto; gap: 14px; min-height: 0; min-width: 0; }
        .side { display: flex; flex-direction: column; gap: 14px; min-height: 0; }
        body.clean .app { grid-template-columns: minmax(0,1fr); }
        body.clean .side, body.clean .dock { display: none; }

        /* ---------- Top bar ---------- */
        .topbar { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; gap: 16px; }
        .brand { display: flex; align-items: center; gap: 12px; }
        .logo { width: 44px; height: 44px; border-radius: 13px; display: grid; place-items: center; font-weight: 900; font-size: 20px;
                background: linear-gradient(135deg, var(--wine), var(--wine-2)); box-shadow: 0 8px 24px rgba(140,28,53,.45); }
        .brand h1 { font-size: 18px; font-weight: 900; letter-spacing: .14em; line-height: 1; }
        .brand p { font-size: 12px; color: var(--muted); margin-top: 4px; letter-spacing: .04em; }
        .headline { text-align: center; min-width: 0; }
        .headline h2 { font-size: clamp(22px, 2.6vw, 36px); font-weight: 900; letter-spacing: -.01em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .chips { display: flex; gap: 8px; justify-content: center; margin-top: 8px; flex-wrap: wrap; }
        .chip { font-size: 12.5px; font-weight: 700; color: var(--muted); padding: 5px 11px; border-radius: 999px; background: var(--panel); border: 1px solid var(--line); }
        .chip b { color: var(--gold-2); font-weight: 800; }
        .right { display: flex; justify-content: flex-end; align-items: center; gap: 12px; }
        .clock { font-variant-numeric: tabular-nums; color: var(--muted); font-weight: 700; font-size: 14px; }
        .live { display: inline-flex; align-items: center; gap: 8px; padding: 7px 14px; border-radius: 999px; font-weight: 900; letter-spacing: .16em; font-size: 12px;
                background: rgba(239,68,68,.14); border: 1px solid rgba(239,68,68,.55); }
        .live i { width: 9px; height: 9px; border-radius: 50%; background: var(--live); animation: pulse 1.4s infinite; }
        @keyframes pulse { 0% { box-shadow: 0 0 0 0 rgba(239,68,68,.7) } 70% { box-shadow: 0 0 0 10px rgba(239,68,68,0) } 100% { box-shadow: 0 0 0 0 rgba(239,68,68,0) } }

        /* ---------- Wheel ---------- */
        .wheel-area { position: relative; min-height: 0; display: grid; place-items: center; }
        .wheel { position: relative; width: 300px; height: 300px; } /* sized by JS to fit the area */
        .wheel canvas { position: absolute; inset: 0; width: 100%; height: 100%; filter: drop-shadow(0 28px 50px rgba(0,0,0,.55)); }
        .pointer { position: absolute; left: 50%; top: -4%; transform: translateX(-50%); width: 9%; aspect-ratio: 1 / 1.25; z-index: 3;
                   filter: drop-shadow(0 6px 8px rgba(0,0,0,.5)); }
        .pointer svg { width: 100%; height: 100%; display: block; }
        .hub { position: absolute; inset: 0; margin: auto; width: 21%; height: 21%; border-radius: 50%; z-index: 2; border: 0; cursor: pointer;
               display: grid; place-items: center; text-align: center; line-height: 1.05;
               font-weight: 900; letter-spacing: .08em; color: var(--gold-ink); font-size: clamp(12px, 1.7vw, 22px);
               background: radial-gradient(circle at 35% 28%, #fff6d1, var(--gold) 55%, #a87200);
               box-shadow: 0 0 0 7px rgba(10,7,16,.85), 0 0 0 9px rgba(245,179,1,.55), 0 14px 34px rgba(0,0,0,.55);
               transition: transform .15s ease; }
        .hub:hover:not(:disabled) { transform: scale(1.04); }
        .hub:disabled { cursor: default; filter: saturate(.4) brightness(.8); }
        .empty-state { position: absolute; inset: 0; display: none; place-items: center; z-index: 4; pointer-events: none; }
        .empty-state.show { display: grid; }
        .empty-card { pointer-events: auto; max-width: 340px; text-align: center; padding: 22px 24px; border-radius: var(--radius);
                      background: rgba(14,10,20,.86); border: 1px solid var(--line); backdrop-filter: blur(6px); }
        .empty-card .ico { font-size: 30px; }
        .empty-card h3 { font-size: 17px; font-weight: 800; margin-top: 8px; }
        .empty-card p { font-size: 13px; color: var(--muted); margin-top: 6px; line-height: 1.5; }

        /* ---------- Control dock ---------- */
        .dock { display: flex; align-items: flex-end; gap: 12px; flex-wrap: wrap; justify-content: center;
                padding: 14px 16px; border-radius: var(--radius); background: var(--panel); border: 1px solid var(--line); }
        .field { display: flex; flex-direction: column; gap: 6px; }
        .field label { font-size: 11px; font-weight: 800; color: var(--muted); letter-spacing: .1em; text-transform: uppercase; }
        .control { height: 48px; border-radius: 12px; border: 1px solid rgba(255,255,255,.14); background: rgba(255,255,255,.05); padding: 0 14px; font-size: 15px; outline: none; }
        .control:focus { border-color: var(--gold); box-shadow: 0 0 0 3px rgba(245,179,1,.2); }
        select.control { min-width: 280px; max-width: 360px; appearance: none; padding-right: 36px;
                         background-image: linear-gradient(45deg, transparent 50%, var(--muted) 50%), linear-gradient(135deg, var(--muted) 50%, transparent 50%);
                         background-position: calc(100% - 18px) 21px, calc(100% - 13px) 21px; background-size: 5px 5px; background-repeat: no-repeat; }
        select.control option { color: #111; }
        .stepper { display: flex; height: 48px; border-radius: 12px; overflow: hidden; border: 1px solid rgba(255,255,255,.14); background: rgba(255,255,255,.05); }
        .stepper button { width: 42px; border: 0; background: transparent; font-size: 20px; font-weight: 800; cursor: pointer; color: var(--muted); }
        .stepper button:hover { background: rgba(255,255,255,.06); color: var(--ink); }
        .stepper input { width: 64px; border: 0; background: transparent; text-align: center; font-size: 17px; font-weight: 800; outline: none; -moz-appearance: textfield; }
        .stepper input::-webkit-outer-spin-button, .stepper input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .btn { height: 48px; border-radius: 12px; padding: 0 18px; font-weight: 800; font-size: 14px; cursor: pointer; border: 1px solid rgba(255,255,255,.16);
               background: transparent; color: var(--muted); display: inline-flex; align-items: center; gap: 8px; text-decoration: none; }
        .btn:hover { color: var(--ink); background: rgba(255,255,255,.05); }
        .btn-spin { height: 48px; padding: 0 34px; border: 0; border-radius: 12px; cursor: pointer; font-weight: 900; font-size: 16px; letter-spacing: .12em;
                    color: var(--gold-ink); background: linear-gradient(135deg, var(--gold-2), var(--gold)); box-shadow: 0 10px 26px rgba(245,179,1,.3); }
        .btn-spin:disabled { opacity: .4; cursor: not-allowed; box-shadow: none; }
        .btn-live { height: 48px; border-radius: 12px; padding: 0 18px; font-weight: 900; font-size: 13.5px; letter-spacing: .06em; cursor: pointer;
                    display: none; align-items: center; gap: 10px; border: 1px solid rgba(239,68,68,.55); color: #fecaca; background: rgba(239,68,68,.08); }
        .btn-live.show { display: inline-flex; }
        .btn-live:hover { background: rgba(239,68,68,.16); }
        .btn-live .dot { width: 10px; height: 10px; border-radius: 50%; background: #ef4444; box-shadow: 0 0 0 0 rgba(239,68,68,.7); }
        .btn-live.on { color: #fff; background: linear-gradient(135deg, #dc2626, #991b1b); border-color: transparent; box-shadow: 0 10px 26px rgba(220,38,38,.35); }
        .btn-live.on .dot { background: #fff; animation: livePulse 1.4s infinite; }
        .btn-live small { font-weight: 700; letter-spacing: 0; opacity: .85; font-size: 12px; }
        @keyframes livePulse { 0% { box-shadow: 0 0 0 0 rgba(255,255,255,.7); } 70% { box-shadow: 0 0 0 9px rgba(255,255,255,0); } 100% { box-shadow: 0 0 0 0 rgba(255,255,255,0); } }
        .app-live-banner { display: none; position: fixed; top: 14px; left: 50%; transform: translateX(-50%); z-index: 40; padding: 8px 16px; border-radius: 999px;
                    background: rgba(220,38,38,.92); color: #fff; font-weight: 800; font-size: 12.5px; letter-spacing: .04em; box-shadow: 0 10px 30px rgba(0,0,0,.35); }
        .app-live-banner.show { display: block; }
        body.clean .app-live-banner { display: none !important; }
        .kbd { font-size: 11.5px; color: var(--dim); text-align: center; width: 100%; }
        .kbd kbd { font-family: inherit; font-weight: 800; color: var(--muted); padding: 1px 6px; border-radius: 5px; border: 1px solid var(--line); background: var(--panel); }

        /* ---------- Side panels ---------- */
        .panel { background: var(--panel); border: 1px solid var(--line); border-radius: var(--radius); padding: 16px; }
        .panel h3 { font-size: 11px; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; color: var(--muted); margin-bottom: 12px; display: flex; justify-content: space-between; }
        .panel h3 span { color: var(--dim); letter-spacing: .04em; }
        .stats { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .stat { padding: 12px; border-radius: 13px; background: rgba(255,255,255,.035); border: 1px solid rgba(255,255,255,.05); }
        .stat b { display: block; font-size: 24px; font-weight: 900; font-variant-numeric: tabular-nums; }
        .stat span { font-size: 10.5px; color: var(--muted); text-transform: uppercase; letter-spacing: .08em; font-weight: 700; }
        .stat.gold b { color: var(--gold-2); }
        .list-panel { flex: 1; min-height: 0; display: flex; flex-direction: column; }
        .list { overflow: auto; min-height: 0; flex: 1; margin: 0 -6px; padding: 0 6px; }
        .list::-webkit-scrollbar { width: 6px; } .list::-webkit-scrollbar-thumb { background: rgba(255,255,255,.12); border-radius: 9px; }
        .row { display: grid; grid-template-columns: 12px minmax(0,1fr) auto; gap: 10px; align-items: center; padding: 10px 2px; border-bottom: 1px solid var(--line); }
        .row:last-child { border-bottom: 0; }
        .row .dot { width: 12px; height: 12px; border-radius: 4px; }
        .row b { display: block; font-size: 14px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .row small { color: var(--muted); font-size: 12px; }
        .row .bar { height: 4px; border-radius: 9px; background: rgba(255,255,255,.08); margin-top: 6px; overflow: hidden; }
        .row .bar i { display: block; height: 100%; border-radius: 9px; }
        .row .od { font-weight: 900; color: var(--gold-2); font-variant-numeric: tabular-nums; font-size: 15px; }
        .row.won { opacity: .35; } .row.won b { text-decoration: line-through; }
        .held-title { font-size: 11px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; color: var(--dim); margin: 14px 0 6px; }
        .held { padding: 8px 2px; border-bottom: 1px dashed var(--line); }
        .held b { font-size: 13px; color: var(--muted); }
        .held p { font-size: 12px; color: #f87171; margin-top: 2px; line-height: 1.4; }
        .placeholder { color: var(--dim); font-size: 13.5px; text-align: center; padding: 26px 8px; line-height: 1.5; }

        /* ---------- Winner overlay ---------- */
        .winner { position: fixed; inset: 0; display: none; place-items: center; z-index: 50; background: rgba(5,3,10,.74); backdrop-filter: blur(5px); }
        .winner.show { display: grid; animation: fade .35s ease; }
        @keyframes fade { from { opacity: 0 } to { opacity: 1 } }
        .card { width: min(720px, 92vw); text-align: center; padding: 40px 44px 32px; border-radius: 28px; position: relative; overflow: hidden;
                background: linear-gradient(165deg, #2a1530, #120a1a 70%); border: 1px solid rgba(245,179,1,.6);
                box-shadow: 0 0 0 6px rgba(245,179,1,.08), 0 30px 80px rgba(0,0,0,.6), 0 0 120px rgba(245,179,1,.18); animation: pop .55s cubic-bezier(.2,1.4,.4,1); }
        @keyframes pop { from { transform: scale(.7) } to { transform: scale(1) } }
        .card .trophy { font-size: 54px; }
        .card .tag { display: inline-block; margin-top: 6px; padding: 5px 14px; border-radius: 999px; font-size: 12px; font-weight: 900; letter-spacing: .22em; color: var(--gold-ink); background: var(--gold); }
        .card h2 { font-size: clamp(32px, 5.4vw, 64px); font-weight: 900; margin: 14px 0 6px; line-height: 1.05; word-break: break-word; }
        .card .owner { color: var(--muted); font-size: 17px; }
        .card .meta { display: flex; gap: 10px; justify-content: center; margin-top: 18px; flex-wrap: wrap; }
        .card .meta span { padding: 8px 14px; border-radius: 12px; background: rgba(255,255,255,.06); font-weight: 800; font-size: 14px; }
        .card .meta span em { font-style: normal; color: var(--gold-2); }
        .card .all { margin-top: 18px; display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; }
        .card .all span { background: rgba(245,179,1,.12); color: var(--gold-2); padding: 6px 12px; border-radius: 999px; font-weight: 800; font-size: 13px; }
        .card .btn-spin { margin-top: 24px; }

        .toast { position: fixed; bottom: 24px; left: 50%; transform: translateX(-50%); z-index: 60; display: none; max-width: 90vw;
                 background: #2a0a12; border: 1px solid #ef4444; color: #fecaca; padding: 12px 18px; border-radius: 12px; font-weight: 600; }
        #confetti { position: fixed; inset: 0; pointer-events: none; z-index: 55; }

        @media (max-width: 1100px) {
            .app { grid-template-columns: minmax(0,1fr); overflow: auto; height: auto; min-height: 100vh; }
            body { overflow: auto; }
            .stage { min-height: 92vh; }
            .side { min-height: 420px; }
        }
    </style>
</head>
<body>
<canvas id="confetti"></canvas>

<div class="app">
    <main class="stage">
        <header class="topbar">
            <div class="brand">
                <div class="logo">N</div>
                <div>
                    <h1>NIYA EKUB</h1>
                    <p>{{ __('filament.live_draw.tagline') }}</p>
                </div>
            </div>
            <div class="headline">
                <h2 id="equbName">{{ __('filament.live_draw.title') }}</h2>
                <div class="chips" id="chips"><span class="chip">{{ __('filament.live_draw.choose') }}</span></div>
            </div>
            <div class="right">
                <span class="clock" id="clock"></span>
                <span class="live"><i></i>LIVE</span>
            </div>
        </header>

        <section class="wheel-area" id="wheelArea">
            <div class="wheel" id="wheelBox">
                <div class="pointer">
                    <svg viewBox="0 0 40 50"><defs><linearGradient id="pg" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#ffe28a"/><stop offset="1" stop-color="#e09b00"/></linearGradient></defs>
                        <path d="M4 4 Q20 0 36 4 L22 46 Q20 50 18 46 Z" fill="url(#pg)" stroke="#2b1b00" stroke-width="2"/></svg>
                </div>
                <canvas id="wheel"></canvas>
                <button class="hub" id="hub" disabled>SPIN</button>
            </div>
            <div class="empty-state" id="emptyState">
                <div class="empty-card">
                    <div class="ico">🎡</div>
                    <h3 id="emptyTitle">{{ __('filament.live_draw.choose') }}</h3>
                    <p id="emptyText"></p>
                </div>
            </div>
        </section>

        <div class="dock">
            <div class="field">
                <label for="equb">{{ __('filament.lottery.equb_group') }}</label>
                <select id="equb" class="control">
                    <option value="">{{ __('filament.draw_lottery.choose_equb') }}</option>
                    @foreach ($options as $id => $label)
                        <option value="{{ $id }}" @selected($initialEqub == $id)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="target">{{ __('filament.live_draw.winners') }}</label>
                <div class="stepper">
                    <button type="button" id="minus" aria-label="-">−</button>
                    <input id="target" type="number" min="1" value="1">
                    <button type="button" id="plus" aria-label="+">+</button>
                </div>
            </div>
            <button class="btn-spin" id="spin" disabled>{{ __('filament.live_draw.spin') }}</button>
            <button class="btn-live" id="live" type="button" title="Show this wheel live in the mobile app to every member of these groups">
                <span class="dot"></span><span id="liveText">Activate live</span>
            </button>
            <button class="btn" id="clean" type="button">⛶ {{ __('filament.live_draw.clean_view') }}</button>
            <a class="btn" href="{{ $backUrl }}">← {{ __('filament.draw_lottery.title') }}</a>
            <p class="kbd"><kbd>Space</kbd> {{ __('filament.live_draw.spin') }} · <kbd>H</kbd> {{ __('filament.live_draw.clean_view') }} · <kbd>F</kbd> Full screen</p>
        </div>
    </main>

    <aside class="side">
        <div class="panel">
            <h3>{{ __('filament.live_draw.pool') }}</h3>
            <div class="stats">
                <div class="stat gold"><b id="sGroups">0</b><span id="lGroups">On the wheel</span></div>
                <div class="stat"><b id="sSeats">0</b><span>Eligible members</span></div>
                <div class="stat"><b id="sCompany">0</b><span>Group Equbs (Family)</span></div>
                <div class="stat"><b id="sPer">0</b><span>{{ __('filament.lottery.per_person') }} (ETB)</span></div>
            </div>
        </div>
        <div class="panel list-panel">
            <h3><span id="listTitle">{{ __('filament.live_draw.groups_and_odds') }}</span> <span id="listCount"></span></h3>
            <div class="list" id="list"><p class="placeholder">—</p></div>
        </div>
    </aside>
</div>

<div class="winner" id="winner">
    <div class="card">
        <div class="trophy">🏆</div>
        <span class="tag" id="wTag">WINNER</span>
        <h2 id="wName">—</h2>
        <p class="owner" id="wOwner"></p>
        <div class="meta" id="wMeta"></div>
        <div class="all" id="wAll"></div>
        <button class="btn-spin" id="wNext">OK</button>
    </div>
</div>
<div class="toast" id="toast"></div>
<div class="app-live-banner" id="liveBanner">● LIVE IN THE APP</div>

<script>
(() => {
    const T = {
        title: @json(__('filament.live_draw.title')),
        round: @json(__('filament.live_draw.round')),
        perPerson: @json(__('filament.lottery.per_person')),
        seats: @json(__('filament.live_draw.seats')),
        company: @json(__('filament.company_seats.company_short')),
        winner: @json(__('filament.live_draw.winner')),
        next: @json(__('filament.live_draw.next_winner')),
        done: @json(__('filament.live_draw.done')),
        noPool: @json(__('filament.lottery.no_pool')),
        held: @json(__('filament.lottery.held_back')),
        confirm: @json(__('filament.live_draw.confirm')),
        choose: @json(__('filament.live_draw.choose')),
        spin: @json(__('filament.live_draw.spin')),
        alreadyWon: @json(__('filament.draw_lottery.already_won')),
        membersWin: @json(__('filament.draw_lottery.members_win')),
    };
    const URLS = { pool: @json(route('admin.live-draw.pool')), spin: @json(route('admin.live-draw.spin')) };
    const LIVE_URLS = {
        start: @json(route('admin.live-draw.live.start')),
        event: @json(route('admin.live-draw.live.event', ['session' => '__ID__'])),
        end: @json(route('admin.live-draw.live.end', ['session' => '__ID__'])),
        status: @json(route('admin.live-draw.live.status', ['session' => '__ID__'])),
    };
    const CSRF = document.querySelector('meta[name=csrf-token]').content;
    const COLORS = ['#8c1c35','#d99a00','#1f4e79','#0f766e','#6d28d9','#c2410c','#be185d','#15803d','#0369a1','#a16207','#4338ca','#b91c1c'];

    const $ = (id) => document.getElementById(id);
    const canvas = $('wheel'), ctx = canvas.getContext('2d');
    let groups = [], equb = null, rotation = 0, busy = false, size = 300, lights = 0;
    // 'members': an Equb drawn member by member (no Group Equbs under it).
    let mode = 'groups';

    const fmt = (n) => Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const toast = (msg) => { const t = $('toast'); t.textContent = msg; t.style.display = 'block'; clearTimeout(toast.t); toast.t = setTimeout(() => t.style.display = 'none', 6000); };

    // ---- Size the wheel to the space it has, so it never overlaps anything.
    function fit() {
        const area = $('wheelArea').getBoundingClientRect();
        size = Math.max(220, Math.floor(Math.min(area.width, area.height) - 24));
        const box = $('wheelBox');
        box.style.width = box.style.height = size + 'px';
        const dpr = window.devicePixelRatio || 1;
        canvas.width = canvas.height = Math.round(size * dpr);
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        draw();
    }
    new ResizeObserver(fit).observe($('wheelArea'));

    // Slice sizes follow each group's real odds. Equal slices if odds are unknown.
    function slices() {
        const total = groups.reduce((s, g) => s + Math.max(0, g.odds), 0);
        let start = 0;
        return groups.map((g, i) => {
            const share = total > 0 ? Math.max(g.odds, 0.0001) / total : 1 / groups.length;
            const s = { g, start, end: start + share * Math.PI * 2, color: COLORS[i % COLORS.length] };
            start = s.end;
            return s;
        });
    }

    function draw() {
        const c = size / 2, rimW = Math.max(10, size * 0.035), R = c - rimW - 2;
        ctx.clearRect(0, 0, size, size);

        // Rim with bulbs
        ctx.save(); ctx.translate(c, c);
        const rim = ctx.createLinearGradient(-c, -c, c, c);
        rim.addColorStop(0, '#ffe08a'); rim.addColorStop(.5, '#c98a00'); rim.addColorStop(1, '#ffd25a');
        ctx.beginPath(); ctx.arc(0, 0, c - 2, 0, Math.PI * 2); ctx.fillStyle = rim; ctx.fill();
        ctx.beginPath(); ctx.arc(0, 0, R + 1, 0, Math.PI * 2); ctx.fillStyle = '#1a0f20'; ctx.fill();
        const bulbs = 24;
        for (let i = 0; i < bulbs; i++) {
            const a = i / bulbs * Math.PI * 2, r = c - rimW / 2 - 2;
            ctx.beginPath(); ctx.arc(Math.cos(a) * r, Math.sin(a) * r, rimW * 0.22, 0, Math.PI * 2);
            const on = (i + lights) % 2 === 0;
            ctx.fillStyle = on ? '#fff7d6' : 'rgba(80,50,0,.6)';
            ctx.shadowColor = on ? '#ffe08a' : 'transparent'; ctx.shadowBlur = on ? 10 : 0;
            ctx.fill();
        }
        ctx.shadowBlur = 0;

        ctx.rotate(rotation);
        if (!groups.length) {
            for (let i = 0; i < 12; i++) {
                ctx.beginPath(); ctx.moveTo(0, 0);
                ctx.arc(0, 0, R, i / 12 * Math.PI * 2, (i + 1) / 12 * Math.PI * 2);
                ctx.closePath(); ctx.fillStyle = i % 2 ? '#211528' : '#28192f'; ctx.fill();
            }
            ctx.restore();
            return;
        }

        for (const s of slices()) {
            ctx.beginPath(); ctx.moveTo(0, 0);
            ctx.arc(0, 0, R, s.start - Math.PI / 2, s.end - Math.PI / 2);
            ctx.closePath();
            const g = ctx.createRadialGradient(0, 0, R * .15, 0, 0, R);
            g.addColorStop(0, shade(s.color, 30)); g.addColorStop(1, s.color);
            ctx.fillStyle = g; ctx.fill();
            ctx.strokeStyle = 'rgba(255,255,255,.28)'; ctx.lineWidth = Math.max(1.5, size / 400); ctx.stroke();

            const span = s.end - s.start;
            if (span < 0.07) continue;
            ctx.save();
            ctx.rotate((s.start + s.end) / 2 - Math.PI / 2);
            ctx.textAlign = 'right'; ctx.textBaseline = 'middle'; ctx.fillStyle = '#fff';
            ctx.shadowColor = 'rgba(0,0,0,.45)'; ctx.shadowBlur = 4;
            const fs = Math.max(11, Math.min(size * 0.042, span * size * 0.16));
            ctx.font = `800 ${fs}px system-ui, sans-serif`;
            let label = s.g.name; const maxW = R * 0.6;
            while (ctx.measureText(label).width > maxW && label.length > 3) label = label.slice(0, -1);
            if (label !== s.g.name) label = label.trim() + '…';
            ctx.fillText(label, R * 0.92, -fs * 0.15);
            ctx.font = `700 ${fs * 0.62}px system-ui, sans-serif`; ctx.globalAlpha = .85;
            ctx.fillText(`${s.g.seats} · ${Number(s.g.odds).toFixed(1)}%`, R * 0.92, fs * 0.75);
            ctx.restore();
        }
        ctx.restore();
    }

    function shade(hex, amt) {
        const n = parseInt(hex.slice(1), 16);
        const f = (v) => Math.max(0, Math.min(255, v + amt));
        return `rgb(${f(n >> 16)},${f((n >> 8) & 255)},${f(n & 255)})`;
    }

    // Twinkle the bulbs when idle.
    setInterval(() => { if (!busy) { lights++; draw(); } }, 700);
    setInterval(() => { $('clock').textContent = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }); }, 1000);

    function render(data) {
        const tot = data?.totals || {};
        $('sGroups').textContent = tot.eligible_groups ?? 0;
        $('sSeats').textContent = tot.member_seats ?? 0;
        $('sCompany').textContent = tot.company_seats ?? 0;
        $('listTitle').textContent = mode === 'members' ? 'Members and chances' : @json(__('filament.live_draw.groups_and_odds'));
        $('sPer').textContent = equb ? fmt(equb.per_person) : 0;

        $('equbName').textContent = equb ? equb.name : T.title;
        $('chips').innerHTML = equb
            ? `<span class="chip">${esc(T.round)} <b>#${equb.round_number}</b></span>
               <span class="chip">${esc(T.perPerson)} <b>${fmt(equb.per_person)} ETB</b></span>
               <span class="chip">${esc(T.alreadyWon)} <b>${data.won_count ?? 0}</b></span>`
            : `<span class="chip">${esc(T.choose)}</span>`;

        const held = data?.held || [];
        $('listCount').textContent = equb ? `${groups.length} / ${groups.length + held.length}` : '';

        let html = '';
        if (groups.length) {
            html += slices().map(s => `
                <div class="row" data-id="${s.g.id}">
                    <span class="dot" style="background:${s.color}"></span>
                    <span><b>${esc(s.g.name)}</b>
                        <small>${mode === 'members'
                            ? esc(s.g.owner || 'Member')
                            : `${s.g.member_seats} ${esc(T.seats)}${s.g.company_seats ? ` + ${s.g.company_seats} ${esc(T.company)}` : ''}`}</small>
                        <div class="bar"><i style="width:${Math.min(100, s.g.odds)}%;background:${s.color}"></i></div></span>
                    <span class="od">${Number(s.g.odds).toFixed(1)}%</span>
                </div>`).join('');
        } else {
            html += `<p class="placeholder">${equb ? esc(mode === 'members' ? 'No member of this Equb is eligible for the draw yet.' : T.noPool) : '—'}</p>`;
        }
        if (held.length) {
            html += `<div class="held-title">${esc(T.held)} (${held.length})</div>` + held.map(h => `
                <div class="held"><b>${esc(h.name)}</b>${h.reason ? `<p>${esc(h.reason)}</p>` : ''}</div>`).join('');
        }
        $('list').innerHTML = html;

        // Empty wheel explains itself.
        const empty = !groups.length;
        $('emptyState').classList.toggle('show', empty);
        if (empty) {
            $('emptyTitle').textContent = equb ? (mode === 'members' ? 'No member is eligible for this draw yet.' : T.noPool) : T.choose;
            $('emptyText').textContent = equb && held.length ? `${held.length} × ${T.held}` : '';
        }
        $('spin').disabled = $('hub').disabled = empty || busy;
        updateLiveButton();
    }

    async function loadPool() {
        const id = $('equb').value;
        groups = []; equb = null;
        if (!id) { render(null); draw(); return; }
        try {
            const res = await fetch(`${URLS.pool}?equb=${encodeURIComponent(id)}`, { headers: { Accept: 'application/json' } });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            equb = data.equb; groups = data.groups || []; mode = data.mode || 'groups';
            render(data); draw();
            if (live && !busy) liveEvent({ type: 'idle', slices: sliceData() });
            const u = new URL(location.href); u.searchParams.set('equb', id); history.replaceState(null, '', u);
        } catch (e) { toast('Could not load the pool: ' + e.message); }
    }

    const ease = (t) => 1 - Math.pow(1 - t, 4);

    // Turn the wheel so a random point inside the winning slice stops under the pointer.
    function pickTarget(groupId) {
        const s = slices().find(x => x.g.id === groupId);
        if (!s) return null;
        const pad = (s.end - s.start) * 0.15;
        return s.start + pad + Math.random() * Math.max(0.0001, (s.end - s.start) - 2 * pad);
    }

    function spinTo(groupId, duration, presetTarget) {
        return new Promise(resolve => {
            const target = presetTarget ?? pickTarget(groupId);
            if (target === null) return resolve();
            const current = ((rotation % (Math.PI * 2)) + Math.PI * 2) % (Math.PI * 2);
            let delta = (Math.PI * 2 - target) - current;
            while (delta < 0) delta += Math.PI * 2;
            delta += Math.PI * 2 * (6 + Math.floor(Math.random() * 3));
            const from = rotation, t0 = performance.now();
            const step = (now) => {
                const t = Math.min(1, (now - t0) / duration);
                rotation = from + delta * ease(t);
                if (Math.floor(now / 90) % 2) lights++;
                draw();
                t < 1 ? requestAnimationFrame(step) : resolve();
            };
            requestAnimationFrame(step);
        });
    }

    function showWinner(w, i, total, all) {
        return new Promise(resolve => {
            $('wTag').textContent = total > 1 ? `${T.winner} ${i + 1} / ${total}` : T.winner;
            $('wName').textContent = w.name;
            $('wOwner').textContent = w.owner || '';
            const g = w._g || {};
            $('wMeta').innerHTML = (mode === 'members' ? '' : `<span><em>${w.seats}</em> ${esc(T.seats)}</span>`)
                + (g.company_seats ? `<span><em>${g.company_seats}</em> ${esc(T.company)}</span>` : '')
                + (g.members_win ? `<span>${esc(T.membersWin)} <em>${fmt(g.members_win)} ETB</em></span>` : '');
            const last = i === total - 1;
            $('wAll').innerHTML = last && total > 1 ? all.map(x => `<span>🏆 ${esc(x.name)}</span>`).join('') : '';
            $('wNext').textContent = last ? T.done : T.next;
            $('winner').classList.add('show');
            confetti();
            $('wNext').onclick = () => { $('winner').classList.remove('show'); resolve(); };
            $('wNext').focus();
        });
    }

    async function spin() {
        if (busy || !equb || !groups.length) return;
        const target = parseInt($('target').value, 10);
        if (!target || target < 1) { toast('Enter how many members should win.'); return; }
        if (!confirm(T.confirm.replace(':equb', equb.name).replace(':target', target))) return;

        busy = true; $('spin').disabled = $('hub').disabled = true; $('hub').textContent = '…';
        liveEvent({ type: 'drawing', target, slices: sliceData() });

        // Keep the wheel moving while the server decides.
        let idle = true;
        const idleSpin = () => { if (!idle) return; rotation += 0.05; draw(); requestAnimationFrame(idleSpin); };
        requestAnimationFrame(idleSpin);

        let data;
        try {
            const res = await fetch(URLS.spin, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify({ equb_group_id: equb.id, target, live: !!live }),
            });
            data = await res.json().catch(() => ({ success: false, message: 'HTTP ' + res.status }));
        } catch (e) { data = { success: false, message: String(e) }; }
        idle = false;

        if (!data.success) {
            toast(data.message || 'The draw could not be run.');
            busy = false; $('hub').textContent = T.spin; render({ totals: {}, held: [] , won_count: 0 }); await loadPool();
            liveEvent({ type: 'idle', slices: sliceData() });
            return;
        }

        if (data.note) toast(data.note);
        const winners = (data.winners || []).map(w => ({ ...w, _g: groups.find(g => g.id === w.id) }));
        for (let i = 0; i < winners.length; i++) {
            const duration = i === 0 ? 7000 : 5000;
            const stopAt = pickTarget(winners[i].id);
            // Live in the app: the server schedules the spin a moment ahead
            // and this wheel waits for the same moment, so the host's screen
            // and every phone start turning together.
            if (live && stopAt !== null) {
                const ev = await liveEvent({
                    type: 'spin', group_id: winners[i].id, stop: stopAt / (Math.PI * 2),
                    duration, index: i, total: winners.length, slices: sliceData(),
                });
                if (ev && ev.starts_in_ms) await idleUntil(ev.starts_in_ms);
            }
            await spinTo(winners[i].id, duration, stopAt);
            liveEvent({ type: 'winner', group_id: winners[i].id });
            document.querySelector(`.row[data-id="${winners[i].id}"]`)?.classList.add('won');
            await showWinner(winners[i], i, winners.length, winners);
            groups = groups.filter(g => g.id !== winners[i].id);   // off the wheel before the next reveal
            draw();
            liveEvent({ type: 'idle', slices: sliceData() });
        }

        busy = false; $('hub').textContent = T.spin;
        await loadPool();
    }

    // ---------------- Live in the mobile app ----------------
    let live = null, livePoll = null;

    const sleep = (ms) => new Promise(r => setTimeout(r, ms));
    // Gentle turning while waiting for the scheduled start.
    async function idleUntil(ms) {
        const end = performance.now() + ms;
        await new Promise(resolve => {
            const step = (now) => { if (now >= end) return resolve(); rotation += 0.012; draw(); requestAnimationFrame(step); };
            requestAnimationFrame(step);
        });
    }

    function sliceData() {
        const full = Math.PI * 2;
        return slices().map(s => ({ id: s.g.id, start: +(s.start / full).toFixed(6), end: +(s.end / full).toFixed(6), color: s.color }));
    }

    async function liveCall(url, body, method = 'POST') {
        try {
            const res = await fetch(url, {
                method,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: method === 'GET' ? undefined : JSON.stringify(body || {}),
            });
            return await res.json().catch(() => ({ success: false, message: 'HTTP ' + res.status }));
        } catch (e) { return { success: false, message: String(e) }; }
    }

    async function liveEvent(body) {
        if (!live) return null;
        const r = await liveCall(LIVE_URLS.event.replace('__ID__', live.id), body);
        if (r && r.viewers !== undefined) setViewers(r.viewers);
        if (r && r.success === false && r.message) toast(r.message);
        return r;
    }

    function setViewers(n) { if (live) { live.viewers = n; updateLiveButton(); } }

    function updateLiveButton() {
        const b = $('live');
        b.classList.toggle('show', !!equb);
        b.classList.toggle('on', !!live);
        $('liveText').innerHTML = live
            ? `LIVE IN APP <small>· ${live.viewers || 0} watching · End</small>`
            : 'Activate live';
        $('liveBanner').classList.toggle('show', !!live);
        $('liveBanner').textContent = live ? `● LIVE IN THE APP · ${live.viewers || 0} watching` : '';
        $('equb').disabled = !!live;
    }

    async function toggleLive() {
        if (busy) return;
        if (live) {
            if (!confirm('End the live draw in the app? Members will see the final results.')) return;
            await liveCall(LIVE_URLS.end.replace('__ID__', live.id), {});
            clearInterval(livePoll); live = null; updateLiveButton();
            toast('Live draw ended in the app.');
            return;
        }
        if (!equb) { toast('Choose an Equb first.'); return; }
        if (!groups.length) { toast('Nobody is eligible for this draw yet, so there is nothing to show live. The list on the right says why each member is held back.'); return; }
        const r = await liveCall(LIVE_URLS.start, {
            equb_group_id: equb.id,
            mode,
            groups: groups.map(g => ({ id: g.id, seats: g.seats, name: g.name })),
        });
        if (!r.success) { toast(r.message || 'Could not start the live draw.'); return; }
        live = { id: r.session.id, viewers: 0 };
        updateLiveButton();
        await liveEvent({ type: 'idle', slices: sliceData() });
        toast('Live! Members of these groups are being notified and can watch in the app.');
        clearInterval(livePoll);
        livePoll = setInterval(async () => {
            if (!live) return;
            const s = await liveCall(LIVE_URLS.status.replace('__ID__', live.id), null, 'GET');
            if (s && s.live === false) { clearInterval(livePoll); live = null; updateLiveButton(); return; }
            if (s && s.viewers !== undefined) setViewers(s.viewers);
        }, 5000);
    }

    window.addEventListener('beforeunload', (e) => { if (live) { e.preventDefault(); e.returnValue = ''; } });

    function confetti() {
        const c = $('confetti'), x = c.getContext('2d');
        c.width = innerWidth; c.height = innerHeight;
        const parts = Array.from({ length: 240 }, () => ({
            x: innerWidth / 2, y: innerHeight / 2.4, vx: (Math.random() - .5) * 20, vy: Math.random() * -17 - 4,
            s: 6 + Math.random() * 8, c: COLORS[Math.floor(Math.random() * COLORS.length)], r: Math.random() * 6, vr: (Math.random() - .5) * .3,
        }));
        const t0 = performance.now();
        const step = (now) => {
            x.clearRect(0, 0, c.width, c.height);
            for (const p of parts) { p.vy += .45; p.x += p.vx; p.y += p.vy; p.r += p.vr;
                x.save(); x.translate(p.x, p.y); x.rotate(p.r); x.fillStyle = p.c; x.fillRect(-p.s / 2, -p.s / 4, p.s, p.s / 2); x.restore(); }
            now - t0 < 3500 ? requestAnimationFrame(step) : x.clearRect(0, 0, c.width, c.height);
        };
        requestAnimationFrame(step);
    }

    const bump = (d) => { const i = $('target'); i.value = Math.max(1, (parseInt(i.value, 10) || 1) + d); };
    $('minus').onclick = () => bump(-1);
    $('plus').onclick = () => bump(1);
    $('equb').addEventListener('change', loadPool);
    $('spin').addEventListener('click', spin);
    $('live').addEventListener('click', toggleLive);
    $('hub').addEventListener('click', spin);
    $('clean').addEventListener('click', () => { document.body.classList.toggle('clean'); });
    document.addEventListener('keydown', (e) => {
        if (['INPUT', 'SELECT'].includes(e.target.tagName)) return;
        if (e.key === 'h' || e.key === 'H') document.body.classList.toggle('clean');
        if (e.key === 'f' || e.key === 'F') document.documentElement.requestFullscreen?.();
        if (e.code === 'Space' && !$('winner').classList.contains('show')) { e.preventDefault(); spin(); }
    });

    $('hub').textContent = T.spin;
    render(null);
    fit();
    if ($('equb').value) loadPool();
})();
</script>
</body>
</html>
