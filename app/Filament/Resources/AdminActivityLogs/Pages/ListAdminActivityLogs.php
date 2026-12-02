<?php

namespace App\Filament\Resources\AdminActivityLogs\Pages;

use App\Filament\Resources\AdminActivityLogs\AdminActivityLogResource;
use App\Filament\Resources\AdminActivityLogs\Widgets\ActivityOverview;
use App\Models\AdminActivityLog;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListAdminActivityLogs extends ListRecords
{
    protected static string $resource = AdminActivityLogResource::class;

    public function getTitle(): string
    {
        return __('Activity log');
    }

    public function getSubheading(): ?string
    {
        return __('Everything done on the admin website — by whom, in which role, on which record, and what changed. Money approvals, feedback and bans each have their own tab.');
    }

    protected function getHeaderWidgets(): array
    {
        return [ActivityOverview::class];
    }

    /**
     * One tab per role, plus the questions asked most often.
     *
     * NOTE: Filament passes arguments to these closures BY NAME, so the
     * query argument must be called $query.
     */
    public function getTabs(): array
    {
        $count = fn (callable $scope): int => (int) rescue(fn () => $scope(AdminActivityLog::query())->where('created_at', '>=', now()->startOfDay())->count(), 0, false);

        $money = fn (Builder $query): Builder => $query->where(fn (Builder $q): Builder => $q
            ->whereIn('action', ['approved', 'rejected'])
            ->orWhere('event', 'payment.topup'));
        $feedback = fn (Builder $query): Builder => $query->where('action', 'feedback');
        $bans = fn (Builder $query): Builder => $query->whereIn('action', ['banned', 'unbanned']);
        $logins = fn (Builder $query): Builder => $query->whereIn('action', ['login', 'logout', 'login_failed']);

        $tabs = [
            'all' => Tab::make(__('All'))->icon('heroicon-o-queue-list')
                ->badge($count(fn (Builder $query): Builder => $query)),
            'money' => Tab::make(__('Money approvals'))->icon('heroicon-o-banknotes')
                ->badge($count($money))->badgeColor('success')
                ->modifyQueryUsing($money),
            'feedback' => Tab::make(__('Feedback & calls'))->icon('heroicon-o-chat-bubble-left-ellipsis')
                ->badge($count($feedback))->modifyQueryUsing($feedback),
            'bans' => Tab::make(__('Bans'))->icon('heroicon-o-no-symbol')
                ->badge($count($bans))->badgeColor('danger')->modifyQueryUsing($bans),
            'logins' => Tab::make(__('Sign-ins'))->icon('heroicon-o-key')
                ->badge($count($logins))->badgeColor('gray')->modifyQueryUsing($logins),
        ];

        // One tab per role that has done anything.
        $roles = rescue(fn () => AdminActivityLog::query()
            ->whereNotNull('role')
            ->distinct()
            ->orderBy('role')
            ->pluck('role'), collect(), false);

        foreach ($roles as $role) {
            $scope = fn (Builder $query): Builder => $query->where('role', $role);
            $tabs['role_'.md5($role)] = Tab::make($role)
                ->icon('heroicon-o-user-group')
                ->badge($count($scope))
                ->badgeColor('info')
                ->modifyQueryUsing($scope);
        }

        return $tabs;
    }
}
