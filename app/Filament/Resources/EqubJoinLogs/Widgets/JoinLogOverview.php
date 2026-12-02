<?php

namespace App\Filament\Resources\EqubJoinLogs\Widgets;

use App\Models\EqubJoinLog;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * User Analysis, at a glance.
 *
 * Eight figures above the Join log, each answering a question an operator
 * would otherwise have to export the log to work out: how fast people are
 * joining, from where, whether they stay, and whether they pay.
 */
class JoinLogOverview extends BaseWidget
{
    protected ?string $pollingInterval = null;

    protected function getColumns(): int | array | null
    {
        return 4;
    }

    protected function getStats(): array
    {
        $now = Carbon::now();

        $total = EqubJoinLog::count();
        $today = EqubJoinLog::where('joined_at', '>=', $now->copy()->startOfDay())->count();
        $yesterday = EqubJoinLog::whereBetween('joined_at', [$now->copy()->subDay()->startOfDay(), $now->copy()->startOfDay()])->count();
        $week = EqubJoinLog::where('joined_at', '>=', $now->copy()->subDays(7))->count();
        $prevWeek = EqubJoinLog::whereBetween('joined_at', [$now->copy()->subDays(14), $now->copy()->subDays(7)])->count();
        $month = EqubJoinLog::where('joined_at', '>=', $now->copy()->startOfMonth())->count();

        // Daily joins for the last 14 days, oldest first, for the sparkline.
        $daily = EqubJoinLog::query()
            ->where('joined_at', '>=', $now->copy()->subDays(13)->startOfDay())
            ->selectRaw('DATE(joined_at) as d, count(*) as c')
            ->groupBy('d')
            ->pluck('c', 'd');
        $spark = collect(range(13, 0))
            ->map(fn (int $ago): int => (int) ($daily[$now->copy()->subDays($ago)->toDateString()] ?? 0))
            ->all();

        $people = EqubJoinLog::whereNotNull('member_id')->distinct('member_id')->count('member_id');
        $repeat = (int) DB::table('equb_join_logs')
            ->whereNotNull('member_id')
            ->select('member_id')
            ->groupBy('member_id')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();

        $bySource = EqubJoinLog::query()
            ->selectRaw('source, count(*) as c')
            ->groupBy('source')
            ->orderByDesc('c')
            ->pluck('c', 'source');
        $topSource = $bySource->keys()->first();
        $sourceLine = $bySource
            ->map(fn ($c, $s): string => (EqubJoinLog::SOURCES[$s] ?? $s).' '.$c)
            ->take(3)
            ->implode(' · ');

        // Retention and payment: read off the live memberships.
        $live = DB::table('equb_join_logs as l')
            ->join('equb_memberships as em', 'em.id', '=', 'l.equb_membership_id');
        $stillActive = (clone $live)->where('em.status', 'active')->count();
        $withMembership = (clone $live)->count();

        $neverPaid = DB::table('equb_join_logs as l')
            ->join('equb_memberships as em', 'em.id', '=', 'l.equb_membership_id')
            ->where('em.status', 'active')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('equb_payments as p')
                ->whereColumn('p.equb_membership_id', 'l.equb_membership_id')
                ->where('p.status', 'paid'))
            ->count();

        $collected = (float) DB::table('equb_payments as p')
            ->join('equb_join_logs as l', 'l.equb_membership_id', '=', 'p.equb_membership_id')
            ->where('p.status', 'paid')
            ->sum('p.amount');

        $committed = (float) EqubJoinLog::query()
            ->where('joined_at', '>=', $now->copy()->startOfMonth())
            ->sum('contribution_amount');

        $topEqub = EqubJoinLog::query()
            ->where('joined_at', '>=', $now->copy()->subDays(30))
            ->whereNotNull('equb_name')
            ->selectRaw('equb_name, count(*) as c')
            ->groupBy('equb_name')
            ->orderByDesc('c')
            ->first();

        $weekTrend = $prevWeek > 0 ? round((($week - $prevWeek) / $prevWeek) * 100) : null;

        return [
            Stat::make(__('Joins today'), number_format($today))
                ->description(__('Yesterday').': '.number_format($yesterday))
                ->descriptionIcon($today >= $yesterday ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                ->chart($spark)
                ->color($today >= $yesterday ? 'success' : 'warning'),

            Stat::make(__('Last 7 days'), number_format($week))
                ->description($weekTrend === null
                    ? __('Previous 7 days').': '.number_format($prevWeek)
                    : ($weekTrend >= 0 ? '+' : '').$weekTrend.'% '.__('vs previous 7 days'))
                ->descriptionIcon(($weekTrend ?? 0) >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                ->color(($weekTrend ?? 0) >= 0 ? 'success' : 'danger'),

            Stat::make(__('This month'), number_format($month))
                ->description(number_format($committed, 0).' ETB '.__('per cycle committed'))
                ->descriptionIcon('heroicon-m-calendar-days')
                ->color('primary'),

            Stat::make(__('All joins'), number_format($total))
                ->description(number_format($people).' '.__('people').' · '.number_format($repeat).' '.__('in more than one Equb'))
                ->descriptionIcon('heroicon-m-users')
                ->color('gray'),

            Stat::make(__('Where they join'), $topSource ? (EqubJoinLog::SOURCES[$topSource] ?? $topSource) : '—')
                ->description($sourceLine ?: '—')
                ->descriptionIcon('heroicon-m-device-phone-mobile')
                ->color('info'),

            Stat::make(__('Still active'), $withMembership > 0 ? round($stillActive / $withMembership * 100).'%' : '—')
                ->description(number_format($stillActive).' '.__('of').' '.number_format($withMembership).' '.__('places'))
                ->descriptionIcon('heroicon-m-heart')
                ->color('success'),

            Stat::make(__('Joined, never paid'), number_format($neverPaid))
                ->description(__('Active places with no paid contribution'))
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color($neverPaid > 0 ? 'danger' : 'success'),

            Stat::make(__('Collected from these joins'), number_format($collected, 0).' ETB')
                ->description($topEqub
                    ? __('Most joined (30 days)').': '.$topEqub->equb_name.' ('.$topEqub->c.')'
                    : __('Paid contributions, all time'))
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
        ];
    }
}
