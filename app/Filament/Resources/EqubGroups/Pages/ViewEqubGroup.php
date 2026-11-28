<?php

namespace App\Filament\Resources\EqubGroups\Pages;

use App\Enums\EqubGroupStatus;
use App\Filament\Resources\EqubGroups\EqubGroupResource;
use App\Models\EqubGroup;
use App\Services\EqubDrawService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use App\Services\Equb\CircleService;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;


class ViewEqubGroup extends ViewRecord
{
    protected static string $resource = EqubGroupResource::class;

    protected function getHeaderActions(): array
    {
        /** @var EqubGroup $record */
        $record = $this->record;

        return [
            // "Members manage": how many members go in each group of this
            // Equb, and when joining a group closes. See CircleService.
            Action::make('members_manage')
                ->label(__('filament.circles.manage'))
                ->icon('heroicon-o-user-group')
                ->color('info')
                ->visible(fn (): bool => ! $record->isMemberCreated() && ! $record->isCircle())
                ->modalHeading(__('filament.circles.manage_heading', ['name' => $record->name]))
                ->modalDescription(__('filament.circles.manage_description', ['name' => $record->name]))
                ->modalIcon('heroicon-o-user-group')
                ->modalWidth('2xl')
                ->modalSubmitActionLabel(__('filament.circles.save'))
                ->fillForm(fn (): array => [
                    'circle_size' => $this->record->circle_size ?: 3,
                    'circle_close_rule' => $this->record->circle_close_rule ?: EqubGroup::CLOSE_AFTER_MONTHS,
                    'circle_close_months' => $this->record->circle_close_months ?: 1,
                    'apply_to_open' => true,
                ])
                ->schema([
                    TextInput::make('circle_size')
                        ->label(__('filament.circles.members_per_group'))
                        ->helperText(__('filament.circles.members_per_group_helper'))
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(1000)
                        ->required()
                        ->suffix(__('filament.circles.members_short')),
                    Radio::make('circle_close_rule')
                        ->label(__('filament.circles.close_rule'))
                        ->options([
                            EqubGroup::CLOSE_AFTER_MONTHS => __('filament.circles.rule_months_label'),
                            EqubGroup::CLOSE_AT_FIRST_DRAW => __('filament.circles.rule_first_draw_label'),
                            EqubGroup::CLOSE_WHEN_FULL => __('filament.circles.rule_full_label'),
                        ])
                        ->descriptions([
                            EqubGroup::CLOSE_AFTER_MONTHS => __('filament.circles.rule_months_help'),
                            EqubGroup::CLOSE_AT_FIRST_DRAW => __('filament.circles.rule_first_draw_help'),
                            EqubGroup::CLOSE_WHEN_FULL => __('filament.circles.rule_full_help'),
                        ])
                        ->required()
                        ->live(),
                    Select::make('circle_close_months')
                        ->label(__('filament.circles.months'))
                        ->options(collect([1, 2, 3, 4, 5, 6, 9, 12])->mapWithKeys(
                            fn (int $m): array => [$m => trans_choice('filament.circles.month_choice', $m, ['count' => $m])]
                        )->toArray())
                        ->required(fn (Get $get): bool => $get('circle_close_rule') === EqubGroup::CLOSE_AFTER_MONTHS)
                        ->visible(fn (Get $get): bool => $get('circle_close_rule') === EqubGroup::CLOSE_AFTER_MONTHS),
                    Toggle::make('apply_to_open')
                        ->label(__('filament.circles.apply_to_open'))
                        ->helperText(fn (): string => ($open = app(CircleService::class)->openCircle($this->record))
                            ? __('filament.circles.apply_to_open_helper', ['name' => $open->name, 'count' => $open->memberSeatCount()])
                            : __('filament.circles.no_open_group')),
                ])
                ->action(function (array $data): void {
                    $result = app(CircleService::class)->saveSettings(
                        $this->record,
                        $data,
                        (bool) ($data['apply_to_open'] ?? false),
                    );

                    $this->record->refresh();

                    Notification::make()->title($result['message'])->success()->send();
                }),

            Action::make('open_registration')
                ->label('Open Registration')
                ->color('success')
                ->icon('heroicon-o-lock-open')
                ->visible(fn (): bool => ! $record->isCircle() && $record->status === EqubGroupStatus::Draft)
                ->action(function (): void {
                    $this->record->update(['status' => EqubGroupStatus::Registration,'registration_open_at'=>now()]);
                    Notification::make()->title('Registration opened.')->success()->send();
                }),
            Action::make('close_registration')
                ->label('Close Registration')
                ->color('warning')
                ->icon('heroicon-o-lock-closed')
                ->visible(fn (): bool => ! $record->isCircle() && $record->status === EqubGroupStatus::Registration)
                ->action(function (): void {
                    $this->record->update([
                        'status' => EqubGroupStatus::Draft,
                        'registration_close_at' => now(),
                    ]);
                    Notification::make()->title('Registration closed.')->success()->send();
                }),
            Action::make('start_equb')
                ->label('Start Equb')
                ->color('success')
                ->icon('heroicon-o-play')
                ->visible(fn (): bool => ! $record->isCircle() && $record->status === EqubGroupStatus::Registration)
                ->action(function (): void {
                    try {
                        app(\App\Services\EqubGroupService::class)->initialize($this->record);
                        Notification::make()->title('Equb started and initialized.')->success()->send();
                    } catch (\RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('run_draw')
                ->label('Run Draw')
                ->color('primary')
                ->icon('heroicon-o-ticket')
                ->visible(fn (): bool => ! $record->isCircle() && $record->status === EqubGroupStatus::Running)
                ->requiresConfirmation()
                ->modalHeading('Confirm Manual Draw')
                ->modalDescription('This will launch the official draw process with a 30-second anticipation for all users.')
                ->modalSubmitActionLabel('Launch Winner Search')
                ->modalSubmitAction(fn (Action $action) => $action->extraAttributes([
                    'x-on:click' => "window.dispatchEvent(new CustomEvent('start-manual-draw', { detail: { equbGroupId: {$record->id} } }))"
                ]))
                ->action(function ($record) {
                    $this->dispatch('start-manual-draw', equbGroupId: $record->id);
                }),
            EditAction::make(),
        ];
    }
}
