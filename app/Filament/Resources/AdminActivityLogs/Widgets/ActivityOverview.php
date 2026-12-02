<?php

namespace App\Filament\Resources\AdminActivityLogs\Widgets;

use App\Models\AdminActivityLog;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Today on the admin website, in four numbers.
 */
class ActivityOverview extends BaseWidget
{
    protected ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $today = now()->startOfDay();
        $base = fn () => AdminActivityLog::query()->where('created_at', '>=', $today);

        $actions = $base()->whereNotIn('action', ['login', 'logout', 'login_failed'])->count();
        $staff = $base()->whereNotNull('user_id')->distinct('user_id')->count('user_id');
        $mostActive = $base()->whereNotNull('user_name')
            ->selectRaw('user_name, count(*) as c')
            ->groupBy('user_name')
            ->orderByDesc('c')
            ->first();

        $approved = $base()->where(fn ($q) => $q->where('action', 'approved')->orWhere('event', 'payment.topup'));
        $approvedCount = (clone $approved)->count();
        $approvedSum = (float) (clone $approved)->sum('amount');

        $failed = $base()->where('action', 'login_failed')->count();
        $deleted = $base()->where('action', 'deleted')->count();

        return [
            Stat::make(__('Actions today'), number_format($actions))
                ->description($mostActive ? __('Most active').': '.$mostActive->user_name.' ('.$mostActive->c.')' : __('Nothing yet today'))
                ->descriptionIcon('heroicon-m-bolt')
                ->color('primary'),
            Stat::make(__('Staff active today'), number_format($staff))
                ->descriptionIcon('heroicon-m-users')
                ->color('info'),
            Stat::make(__('Money approved today'), number_format($approvedSum, 2).' ETB')
                ->description(number_format($approvedCount).' '.__('approvals / top-ups'))
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
            Stat::make(__('Failed sign-ins today'), number_format($failed))
                ->description(number_format($deleted).' '.__('records deleted today'))
                ->descriptionIcon('heroicon-m-shield-exclamation')
                ->color($failed > 0 || $deleted > 0 ? 'danger' : 'gray'),
        ];
    }
}
