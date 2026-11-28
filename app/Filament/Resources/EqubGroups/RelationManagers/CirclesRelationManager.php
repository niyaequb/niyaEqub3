<?php

namespace App\Filament\Resources\EqubGroups\RelationManagers;

use App\Models\EqubGroup;
use App\Services\Equb\CircleService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The member groups of a platform Equb ("Raha Daily 1", "Raha Daily 2"…),
 * on its View page. Sizes and closing rules are set with "Members manage".
 */
class CirclesRelationManager extends RelationManager
{
    protected static string $relationship = 'circles';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('filament.circles.title');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        /** @var EqubGroup $ownerRecord */
        return ! $ownerRecord->isMemberCreated() && ! $ownerRecord->isCircle();
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('circle_number', 'desc')
            ->emptyStateHeading(__('filament.circles.empty_heading'))
            ->emptyStateDescription(__('filament.circles.empty_description'))
            ->emptyStateIcon('heroicon-o-user-group')
            // Open a group to see and manage its members.
            ->recordUrl(fn (EqubGroup $r): string => \App\Filament\Resources\EqubGroups\EqubGroupResource::getUrl('view', ['record' => $r]))
            ->columns([
                TextColumn::make('name')
                    ->label(__('filament.circles.group'))
                    ->weight('bold')
                    ->description(fn (EqubGroup $r): string => __('filament.circles.size_line', ['size' => (int) $r->max_members]))
                    ->sortable(['circle_number']),

                TextColumn::make('seats')
                    ->label(__('filament.circles.seats'))
                    ->state(function (EqubGroup $r): string {
                        $members = $r->memberSeatCount();
                        $company = (int) $r->company_seats;
                        $text = $members.' '.__('filament.circles.members_short');
                        if ($company > 0) {
                            $text .= ' + '.$company.' '.__('filament.company_seats.company_short');
                        }

                        return $text.' / '.(int) $r->max_members;
                    })
                    ->badge()
                    ->color(fn (EqubGroup $r): string => (int) $r->company_seats > 0 ? 'warning' : 'gray'),

                TextColumn::make('state')
                    ->label(__('filament.circles.status'))
                    ->state(fn (EqubGroup $r): string => $r->circleState())
                    ->formatStateUsing(fn (string $state): string => __('filament.circles.state_'.$state))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'open' => 'success',
                        'full' => 'info',
                        'won' => 'primary',
                        default => 'gray',
                    }),

                TextColumn::make('closing')
                    ->label(__('filament.circles.joining_closes'))
                    ->state(function (EqubGroup $r): string {
                        if ($r->company_filled_at) {
                            return __('filament.circles.closed_on', ['date' => $r->company_filled_at->format('d M Y H:i')]);
                        }
                        if ($r->members_close_at) {
                            return $r->members_close_at->format('d M Y H:i');
                        }
                        if ($r->close_on_first_draw) {
                            return __('filament.circles.rule_first_draw');
                        }
                        if ($r->parentGroup?->circle_close_rule === EqubGroup::CLOSE_AFTER_MONTHS) {
                            return __('filament.circles.after_first_member');
                        }

                        return __('filament.circles.rule_full');
                    }),

                TextColumn::make('created_at')
                    ->label(__('filament.circles.started'))
                    ->dateTime('d M Y')
                    ->toggleable(),
            ])
            ->recordActions([
                Action::make('resize')
                    ->label(__('filament.circles.change_size'))
                    ->icon('heroicon-o-arrows-up-down')
                    ->color('gray')
                    ->visible(fn (EqubGroup $r): bool => ! $r->company_filled_at && ! $r->has_won_round)
                    ->fillForm(fn (EqubGroup $r): array => ['max_members' => $r->max_members])
                    ->schema(fn (EqubGroup $r): array => [
                        TextInput::make('max_members')
                            ->label(__('filament.circles.members_per_group'))
                            ->numeric()
                            ->integer()
                            ->required()
                            ->minValue(max(1, $r->memberSeatCount()))
                            ->maxValue(1000)
                            ->helperText(__('filament.circles.min_helper', ['count' => $r->memberSeatCount()])),
                    ])
                    ->action(function (EqubGroup $record, array $data): void {
                        $record->update(['max_members' => (int) $data['max_members']]);
                        Notification::make()->title(__('filament.circles.resized'))->success()->send();
                    }),

                Action::make('closeNow')
                    ->label(__('filament.circles.close_now'))
                    ->icon('heroicon-o-lock-closed')
                    ->color('warning')
                    ->visible(fn (EqubGroup $r): bool => ! $r->company_filled_at && ! $r->has_won_round && $r->memberSeatCount() > 0)
                    ->requiresConfirmation()
                    ->modalHeading(fn (EqubGroup $r): string => __('filament.circles.close_heading', ['name' => $r->name]))
                    ->modalDescription(fn (EqubGroup $r): string => __('filament.circles.close_description', [
                        'count' => $r->seatsToFill(),
                    ]))
                    ->action(function (EqubGroup $record): void {
                        $added = app(CircleService::class)->close($record);
                        Notification::make()
                            ->title(__('filament.circles.closed_notice', ['name' => $record->name, 'count' => $added]))
                            ->success()
                            ->send();
                    }),
            ]);
    }
}
