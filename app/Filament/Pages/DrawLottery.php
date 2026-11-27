<?php

namespace App\Filament\Pages;

use App\Filament\Resources\EqubDraws\EqubDrawResource;
use App\Models\EqubGroup;
use App\Services\Equb\DrawBoardService;
use App\Services\GroupEqubLotteryService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Draw Lottery — the full page that replaced the old "Draw Lottery" modal.
 *
 * A round pays out real money and cannot be undone, so the page shows the
 * whole pool before anything is drawn: every Group Equb, how many of its seats
 * are members and how many the company is funding, what its members have paid
 * in, what it would win with and without the company's share, its chance of
 * winning, and — for the ones held back — who is holding it back and why.
 *
 * Running the round goes through GroupEqubLotteryService::draw(), exactly as
 * the modal did: automatic (a target number of winning members, balanced
 * from whole groups) or manual (groups picked by hand, recorded as such).
 */
class DrawLottery extends Page
{
    protected string $view = 'filament.pages.draw-lottery';

    protected static ?string $slug = 'equb-draws/lottery';

    protected static bool $shouldRegisterNavigation = false;

    /** Typed loosely: the select and number input send '' when cleared. */
    public $equbId = null;

    public string $mode = 'automatic';

    public $target = null;

    /** @var array<int, int|string> Group ids picked in manual mode. */
    public array $selected = [];

    public string $search = '';

    public bool $showHeld = true;

    /** @var array<string, mixed>|null The round just run, for the result banner. */
    public ?array $lastResult = null;

    public static function canAccess(): bool
    {
        return Auth::check() && (
            Auth::user()->hasRole('Super Admin')
            || Auth::user()->can('equb-draws.create')
        );
    }

    public function mount(): void
    {
        $requested = (int) request()->query('equb', 0);

        if ($requested > 0 && EqubGroup::whereKey($requested)->whereNull('owner_member_id')->exists()) {
            $this->equbId = $requested;
        }
    }

    public function getTitle(): string
    {
        return __('filament.draw_lottery.title');
    }

    public function getSubheading(): ?string
    {
        return __('filament.draw_lottery.subheading');
    }

    public function getBreadcrumbs(): array
    {
        return [
            EqubDrawResource::getUrl('index') => __('filament.equb_draw.title'),
            __('filament.draw_lottery.title'),
        ];
    }

    public function updatedEqubId(): void
    {
        $this->selected = [];
        $this->lastResult = null;
    }

    public function updatedMode(): void
    {
        $this->selected = [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('liveDraw')
                ->label(__('filament.live_draw.open'))
                ->icon('heroicon-o-video-camera')
                ->color('danger')
                ->url(fn (): string => route('admin.live-draw', array_filter(['equb' => $this->equbId])))
                ->openUrlInNewTab(),

            Action::make('drawSettings')
                ->label(__('filament.draw_settings.nav'))
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('gray')
                ->url(fn (): string => DrawSettings::getUrl())
                ->visible(fn (): bool => DrawSettings::canAccess()),

            Action::make('back')
                ->label(__('filament.draw_lottery.all_rounds'))
                ->icon('heroicon-o-list-bullet')
                ->color('gray')
                ->url(fn (): string => EqubDrawResource::getUrl('index')),
        ];
    }

    /** The big button. Confirms first: a round pays out and cannot be undone. */
    public function runDrawAction(): Action
    {
        return Action::make('runDraw')
            ->label(__('filament.lottery.run'))
            ->icon('heroicon-o-sparkles')
            ->color('primary')
            ->size(\Filament\Support\Enums\Size::ExtraLarge)
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-exclamation-triangle')
            ->modalHeading(__('filament.draw_lottery.confirm_heading'))
            ->modalDescription(fn (): string => $this->confirmText())
            ->modalSubmitActionLabel(__('filament.draw_lottery.confirm_submit'))
            ->disabled(fn (): bool => ! $this->canRun())
            ->action(fn () => $this->run());
    }

    protected function canRun(): bool
    {
        if (! $this->equbId) {
            return false;
        }

        return $this->mode === 'manual'
            ? $this->selected !== []
            : (int) $this->target > 0;
    }

    protected function confirmText(): string
    {
        $equb = EqubGroup::find($this->equbId);

        if ($this->mode === 'manual') {
            $names = EqubGroup::whereIn('id', $this->selected)->pluck('name')->implode(', ');

            return __('filament.draw_lottery.confirm_manual', [
                'equb' => $equb?->name ?? '',
                'groups' => $names,
            ]);
        }

        return __('filament.draw_lottery.confirm_automatic', [
            'equb' => $equb?->name ?? '',
            'target' => (int) $this->target,
        ]);
    }

    public function run(): void
    {
        $parent = $this->equbId ? EqubGroup::find((int) $this->equbId) : null;

        if (! $parent) {
            Notification::make()->title(__('filament.lottery.group_missing'))->danger()->send();

            return;
        }

        // A double click arriving twice: if a round was drawn seconds ago it
        // was this one.
        $lastDraw = $parent->draws()->latest('draw_date')->first();

        if ($lastDraw && $lastDraw->draw_date?->gt(now()->subSeconds(10))) {
            Notification::make()->title(__('filament.lottery.already_running'))->warning()->send();

            return;
        }

        $result = app(GroupEqubLotteryService::class)->draw(
            $parent,
            $this->mode === 'automatic' ? (int) $this->target : null,
            $this->mode === 'manual' ? array_map('intval', $this->selected) : [],
            Auth::id(),
        );

        if (! $result['success']) {
            Notification::make()
                ->title(__('filament.lottery.not_run'))
                ->body($result['message'] ?? '')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $this->lastResult = [
            'draw_id' => $result['draw']->id,
            'round' => $result['draw']->round_number,
            'members_won' => $result['members_won'],
            'winners' => $result['winners']->map(fn (EqubGroup $g): array => [
                'name' => $g->name,
                'seats' => (int) $g->head_count,
            ])->values()->all(),
            'url' => EqubDrawResource::getUrl('view', ['record' => $result['draw']]),
        ];

        $this->selected = [];

        Notification::make()
            ->title(__('filament.lottery.done', ['count' => $result['members_won']]))
            ->body($result['winners']->pluck('name')->implode(', '))
            ->success()
            ->send();
    }

    public function toggleGroup(int $id): void
    {
        $ids = array_map('intval', $this->selected);

        $this->selected = in_array($id, $ids, true)
            ? array_values(array_diff($ids, [$id]))
            : [...$ids, $id];
    }

    protected function getViewData(): array
    {
        $service = app(DrawBoardService::class);
        $board = $service->board($this->equbId ? (int) $this->equbId : null);

        $rows = $board['rows'];

        if (trim($this->search) !== '') {
            $needle = mb_strtolower(trim($this->search));
            $rows = $rows->filter(fn (array $r): bool => str_contains(mb_strtolower($r['name'].' '.$r['owner']), $needle));
        }

        if (! $this->showHeld) {
            $rows = $rows->where('eligible', true);
        }

        $selectedIds = array_map('intval', $this->selected);
        $picked = $board['rows']->whereIn('id', $selectedIds);

        return [
            'options' => $service->equbOptions(),
            'board' => $board,
            'rows' => $rows->values(),
            'selectedIds' => $selectedIds,
            'pickedSeats' => (int) $picked->sum('head_count'),
            'pickedMembersWin' => (float) $picked->sum('members_win'),
        ];
    }
}
