<?php

namespace App\Filament\Resources\EqubDraws\Pages;

use App\Filament\Pages\DrawLottery;
use App\Filament\Pages\DrawSettings;
use App\Filament\Resources\EqubDraws\EqubDrawResource;
use App\Filament\Resources\EqubDraws\Widgets\DrawOverview;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

/**
 * The list of rounds, and the way into running a new one.
 *
 * Running a round used to be a modal here. It is now two full screens:
 *
 *   Draw Lottery  (DrawLottery page) — every Group Equb in the pool with its
 *                 seats (members and company), money paid in, company fund,
 *                 what it would win, its odds, and who is held back and why.
 *   Live Draw     (LiveDrawController) — a full-screen wheel for running an
 *                 automatic round in front of a live-stream audience.
 */
class ListEqubDraws extends ListRecords
{
    protected static string $resource = EqubDrawResource::class;

    public function getSubheading(): ?string
    {
        return __('filament.equb_draw.subheading');
    }

    protected function getHeaderWidgets(): array
    {
        return [
            DrawOverview::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 4;
    }

    protected function getHeaderActions(): array
    {
        return [
            // Live Draw: the full-screen wheel for running a round on a live
            // stream (TikTok or any social media). Opens in a new tab so the
            // panel stays usable behind it.
            Action::make('liveDraw')
                ->label(__('filament.live_draw.open'))
                ->icon('heroicon-o-video-camera')
                ->color('danger')
                ->visible(fn (): bool => DrawLottery::canAccess())
                ->url(fn (): string => route('admin.live-draw'))
                ->openUrlInNewTab(),

            // Next to the draw button on purpose. The rules and the act of
            // running a round under them belong on the same screen — an
            // admin who does not like what the pool looks like should be one
            // click from the settings that shaped it.
            Action::make('drawSettings')
                ->label(__('filament.draw_settings.nav'))
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('gray')
                ->url(fn (): string => DrawSettings::getUrl())
                ->visible(fn (): bool => DrawSettings::canAccess()),

            Action::make('drawLottery')
                ->label(__('filament.lottery.draw_lottery'))
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->visible(fn (): bool => DrawLottery::canAccess())
                // A full page now, not a modal: the pool, the money and the
                // odds of every Group Equb need the room. See DrawLottery.
                ->url(fn (): string => DrawLottery::getUrl()),
        ];
    }
}
