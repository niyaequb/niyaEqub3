<?php

namespace App\Filament\Resources\Bans\Pages;

use App\Filament\Resources\Bans\BanResource;
use App\Models\Ban;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListBans extends ListRecords
{
    protected static string $resource = BanResource::class;

    public function getSubheading(): ?string
    {
        return __('A banned person cannot sign in to the app, cannot register again with the same number, and staff cannot reach this website. Their Equbs and payments are not touched.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('Ban someone'))->icon('heroicon-o-no-symbol')->color('danger'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'active';
    }

    /** NOTE: the closure argument must be called $query (Filament passes it by name). */
    public function getTabs(): array
    {
        $count = fn (callable $scope): int => (int) rescue(fn () => $scope(Ban::query())->count(), 0, false);

        $active = fn (Builder $query): Builder => $query->inForce();
        $expired = fn (Builder $query): Builder => $query->whereNull('lifted_at')->whereNotNull('banned_until')->where('banned_until', '<=', now());
        $lifted = fn (Builder $query): Builder => $query->whereNotNull('lifted_at');

        return [
            'active' => Tab::make(__('In force'))->icon('heroicon-o-no-symbol')->badge($count($active))->badgeColor('danger')->modifyQueryUsing($active),
            'expired' => Tab::make(__('Expired'))->badge($count($expired))->badgeColor('gray')->modifyQueryUsing($expired),
            'lifted' => Tab::make(__('Lifted'))->badge($count($lifted))->badgeColor('success')->modifyQueryUsing($lifted),
            'all' => Tab::make(__('All')),
        ];
    }
}
