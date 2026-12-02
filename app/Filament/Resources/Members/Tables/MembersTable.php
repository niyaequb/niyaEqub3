<?php

namespace App\Filament\Resources\Members\Tables;

use App\Filament\Resources\Members\Actions\MemberExportAction;
use App\Models\Member;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class MembersTable
{
    public static function configure(Table $table): Table
    {
        $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                TextColumn::make('full_name')
                    ->label('Full Name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('user.phone')
                    ->label('Phone')
                    ->searchable(),
                IconColumn::make('user.is_active')
                    ->label('Active')
                    ->boolean()
                    ->getStateUsing(fn (Member $record): bool => (bool) $record->user?->is_active)
                    ->sortable(),
                IconColumn::make('user.phone_verified_at')
                    ->label('Phone Verified')
                    ->boolean()
                    ->getStateUsing(fn (Member $record): bool => (bool) $record->user?->phone_verified_at)
                    ->sortable(),
                TextColumn::make('address')
                    ->label('Address')
                    ->searchable()
                    ->limit(40)
                    ->tooltip(fn (Member $record): ?string => $record->address)
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('city')
                    ->label('City')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('agent.name')
                    ->label('Agent')
                    ->getStateUsing(fn (Member $record): ?string => $record->agent?->user?->name)
                    ->toggleable(),
                TextColumn::make('registered_via')
                    ->label('Registered Via')
                    ->badge(),
                TextColumn::make('referral_code_used')
                    ->label('Referral Code')
                    ->toggleable(),
                TextColumn::make('registered_at')
                    ->label('Registered At')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label('Created At')
                    ->dateTime()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('address')
                    ->schema([
                        TextInput::make('address')
                            ->label('Address')
                            ->placeholder('e.g. Bole, Kirkos, 22 Mazoria')
                            ->prefixIcon('heroicon-m-map-pin'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['address'] ?? null),
                        fn (Builder $query) => $query->where('address', 'like', '%'.trim($data['address']).'%'),
                    ))
                    ->indicateUsing(fn (array $data): array => filled($data['address'] ?? null)
                        ? ['Address: '.$data['address']]
                        : []),
                SelectFilter::make('city')
                    ->label('City')
                    ->options(fn (): array => Member::query()
                        ->whereNotNull('city')
                        ->where('city', '!=', '')
                        ->distinct()
                        ->orderBy('city')
                        ->pluck('city', 'city')
                        ->all())
                    ->searchable(),
            ])
            ->headerActions([
                MemberExportAction::make(),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->visible(fn (): bool =>
                        Auth::check() &&
                         ( Auth::user()->hasRole('Super Admin') || Auth::user()->can('members.index'))),
                    EditAction::make()
                        ->visible(fn (): bool =>
                        Auth::check() &&
                         ( Auth::user()->hasRole('Super Admin') || Auth::user()->can('members.edit'))),
                    Action::make('activate')
                        ->label('Activate')
                        ->color('success')
                        ->icon('heroicon-s-check-circle')
                        ->visible(function (Member $record): bool {
                            return Auth::check() &&
                             (Auth::user()->hasRole('Super Admin') || Auth::user()->can('members.edit')) && ! (bool) $record->user?->is_active;
                        })
                        ->action(function (Member $record): void {
                            $record->user?->update(['is_active' => true]);
                        }),
                    Action::make('deactivate')
                        ->label('Deactivate')
                        ->color('danger')
                        ->icon('heroicon-s-x-mark')
                        ->visible(function (Member $record): bool {
                            return Auth::check() &&
                             (Auth::user()->hasRole('Super Admin') || Auth::user()->can('members.edit')) && (bool) $record->user?->is_active;
                        })
                        ->action(function (Member $record): void {
                            $record->user?->update(['is_active' => false]);
                        }),
                    // Ban: stops the person signing in at all (and coming
                    // back on the same number). Stronger than Deactivate,
                    // and always with a reason and an end date or
                    // "permanent". Managed under Audit & Security → Bans.
                    Action::make('ban')
                        ->label('Ban')
                        ->color('danger')
                        ->icon('heroicon-s-no-symbol')
                        ->visible(fn (Member $record): bool => Auth::check()
                            && (Auth::user()->hasRole('Super Admin') || Auth::user()->can('bans.create'))
                            && $record->user !== null
                            && ! $record->user->isBanned())
                        ->modalHeading(fn (Member $record): string => 'Ban '.($record->full_name ?: $record->user?->phone))
                        ->modalDescription('They are signed out on their next request and cannot sign in or register again with this number. Their Equbs and payments are not touched.')
                        ->schema([
                            \Filament\Forms\Components\Select::make('category')
                                ->label('Category')
                                ->options(\App\Models\Ban::CATEGORIES)
                                ->required(),
                            \Filament\Forms\Components\Select::make('duration')
                                ->label('Duration')
                                ->options(\App\Filament\Resources\Bans\BanResource::DURATIONS)
                                ->default('7d')
                                ->live()
                                ->required(),
                            \Filament\Forms\Components\DateTimePicker::make('banned_until')
                                ->label('Until')
                                ->seconds(false)
                                ->minDate(now())
                                ->visible(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => $get('duration') === 'custom')
                                ->required(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => $get('duration') === 'custom'),
                            \Filament\Forms\Components\Textarea::make('reason')
                                ->label('Reason (shown to the member)')
                                ->rows(3)
                                ->required()
                                ->maxLength(1000),
                        ])
                        ->action(function (Member $record, array $data): void {
                            $until = match ($data['duration']) {
                                '1d' => now()->addDay(),
                                '3d' => now()->addDays(3),
                                '7d' => now()->addDays(7),
                                '30d' => now()->addDays(30),
                                '90d' => now()->addDays(90),
                                'custom' => $data['banned_until'] ?? null,
                                default => null,
                            };

                            \App\Models\Ban::create([
                                'user_id' => $record->user_id,
                                'phone' => $record->user?->phone,
                                'name' => $record->full_name ?: $record->user?->name,
                                'category' => $data['category'],
                                'reason' => $data['reason'],
                                'banned_until' => $until,
                                'banned_by' => Auth::id(),
                            ]);

                            \Filament\Notifications\Notification::make()
                                ->title('Member banned')
                                ->success()
                                ->send();
                        }),
                    Action::make('verify_phone')
                        ->label('Verify Phone')
                        ->color('success')
                        ->icon('heroicon-s-check-circle')
                        ->visible(function (Member $record): bool {
                            return Auth::check() &&
                             (Auth::user()->hasRole('Super Admin') || Auth::user()->can('members.edit')) && ! (bool) $record->user?->phone_verified_at;
                        })
                        ->action(function (Member $record): void {
                            $record->user?->update(['phone_verified_at' => now()]);
                        }),
                    Action::make('unverify_phone')
                        ->label('Unverify Phone')
                        ->color('danger')
                        ->icon('heroicon-s-x-circle')
                        ->visible(function (Member $record): bool {
                            return Auth::check() &&
                             (Auth::user()->hasRole('Super Admin') || Auth::user()->can('members.edit')) && (bool) $record->user?->phone_verified_at;
                        })
                        ->action(function (Member $record): void {
                            $record->user?->update(['phone_verified_at' => null]);
                        }),
                    DeleteAction::make()
                        ->visible(function (Member $record): bool {
                            return Auth::check() &&
                             (Auth::user()->hasRole('Super Admin') || Auth::user()->can('members.delete'));
                        })
                        ->action(function (Member $record): void {
                            if ($record->user) {
                                $record->user->delete();
                            } else {
                                $record->delete();
                            }
                        }),
                ])
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->iconButton()
                    ->label(''),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    MemberExportAction::makeBulk(),
                    DeleteBulkAction::make()
                        ->visible(function (): bool {
                            return Auth::check() &&
                             (Auth::user()->hasRole('Super Admin') || Auth::user()->can('members.delete'));
                        }),
                ]),
            ]);

        return $table;
    }
}
