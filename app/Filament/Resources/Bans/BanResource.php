<?php

namespace App\Filament\Resources\Bans;

use App\Filament\Resources\Bans\Pages\CreateBan;
use App\Filament\Resources\Bans\Pages\ListBans;
use App\Models\Ban;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Admin → Audit & Security → Bans.
 *
 * Block a member (or a staff account, or just a phone number) from the app.
 * Temporary or permanent, always with a reason. Lifting a ban keeps the
 * record and asks why. Money and Equb places are never touched.
 */
class BanResource extends Resource
{
    protected static ?string $model = Ban::class;

    protected static ?string $slug = 'bans';

    protected static ?int $navigationSort = 20;

    public static function getNavigationIcon(): ?string
    {
        return 'heroicon-o-no-symbol';
    }

    public static function getNavigationLabel(): string
    {
        return __('Bans');
    }

    public static function getModelLabel(): string
    {
        return __('ban');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Bans');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Audit & Security');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = (int) rescue(fn () => Ban::query()->inForce()->count(), 0, false);

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    protected static function allowed(string $ability = 'index'): bool
    {
        return Auth::check()
            && (Auth::user()->hasRole('Super Admin') || Auth::user()->can('bans.'.$ability));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::allowed();
    }

    public static function canViewAny(): bool
    {
        return static::allowed();
    }

    public static function canCreate(): bool
    {
        return static::allowed('create');
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['user.member', 'bannedBy', 'liftedBy']);
    }

    /** "1 day" … "Permanent" → a date or null. */
    public const DURATIONS = [
        '1d' => '1 day',
        '3d' => '3 days',
        '7d' => '7 days',
        '30d' => '30 days',
        '90d' => '90 days',
        'custom' => 'Until a date',
        'permanent' => 'Permanent',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Who'))
                ->description(__('Pick an account, or type a phone number to block it even if no account exists yet.'))
                ->columns(2)
                ->schema([
                    Select::make('user_id')
                        ->label(__('Account'))
                        ->searchable()
                        ->live()
                        ->getSearchResultsUsing(fn (string $search): array => User::query()
                            ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                                ->orWhere('phone', 'like', "%{$search}%")
                                ->orWhereHas('member', fn ($m) => $m->where('full_name', 'like', "%{$search}%")))
                            ->limit(30)
                            ->get()
                            ->mapWithKeys(fn (User $u): array => [$u->id => static::userLabel($u)])
                            ->all())
                        ->getOptionLabelUsing(fn ($value): string => static::userLabel(User::find($value)))
                        ->afterStateUpdated(function ($state, Set $set): void {
                            $user = $state ? User::with('member')->find($state) : null;
                            $set('phone', $user?->phone);
                            $set('name', $user?->member?->full_name ?: $user?->name);
                        })
                        ->default(fn (): ?int => request()->integer('user') ?: null)
                        ->required(fn (Get $get): bool => blank($get('phone'))),

                    TextInput::make('phone')
                        ->label(__('Phone'))
                        ->tel()
                        ->maxLength(32)
                        ->required(fn (Get $get): bool => blank($get('user_id')))
                        ->helperText(__('Any format: 0911…, 251911…, +251911… all match.'))
                        ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get): void {
                            $existing = Ban::activeFor($get('user_id') ? User::find($get('user_id')) : null, $value);
                            if ($existing) {
                                $fail(__('This account or number is already banned (ban #:id).', ['id' => $existing->id]));
                            }
                        }),

                    TextInput::make('name')
                        ->label(__('Name'))
                        ->maxLength(255)
                        ->columnSpanFull(),
                ]),

            Section::make(__('Why and for how long'))
                ->columns(2)
                ->schema([
                    Select::make('category')
                        ->label(__('Category'))
                        ->options(Ban::CATEGORIES)
                        ->required(),

                    ToggleButtons::make('duration')
                        ->label(__('Duration'))
                        ->options(static::DURATIONS)
                        ->default('7d')
                        ->inline()
                        ->live()
                        ->required()
                        ->dehydrated(false)
                        ->afterStateUpdated(function ($state, Set $set): void {
                            $set('banned_until', match ($state) {
                                '1d' => now()->addDay(),
                                '3d' => now()->addDays(3),
                                '7d' => now()->addDays(7),
                                '30d' => now()->addDays(30),
                                '90d' => now()->addDays(90),
                                default => null,
                            });
                        }),

                    DateTimePicker::make('banned_until')
                        ->label(__('Banned until'))
                        ->seconds(false)
                        ->minDate(now())
                        ->default(now()->addDays(7))
                        ->visible(fn (Get $get): bool => $get('duration') !== 'permanent')
                        ->required(fn (Get $get): bool => $get('duration') !== 'permanent')
                        ->helperText(__('The ban ends by itself at this time.')),

                    Textarea::make('reason')
                        ->label(__('Reason'))
                        ->helperText(__('Shown to the person when they try to sign in. Be clear and polite.'))
                        ->rows(3)
                        ->maxLength(1000)
                        ->required()
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function userLabel(?User $user): string
    {
        if (! $user) {
            return '—';
        }

        $name = $user->member?->full_name ?: $user->name ?: 'User #'.$user->id;

        return $name.' · '.($user->phone ?? '—').' · '.ucfirst((string) $user->type);
    }

    public static function table(Table $table): Table
    {
        $table
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->columns([
                TextColumn::make('name')
                    ->label(__('Person'))
                    ->weight('bold')
                    ->placeholder('—')
                    ->description(fn (Ban $r): ?string => $r->phone)
                    ->searchable(['name', 'phone']),

                TextColumn::make('state')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (Ban $r): string => $r->state())
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'active' => __('Banned'),
                        'expired' => __('Expired'),
                        'lifted' => __('Lifted'),
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'danger',
                        'expired' => 'gray',
                        'lifted' => 'success',
                        default => 'gray',
                    }),

                TextColumn::make('category')
                    ->label(__('Category'))
                    ->formatStateUsing(fn (?string $state): string => Ban::CATEGORIES[$state] ?? (string) $state)
                    ->placeholder('—'),

                TextColumn::make('reason')
                    ->label(__('Reason'))
                    ->limit(60)
                    ->tooltip(fn (Ban $r): ?string => $r->reason)
                    ->wrap(),

                TextColumn::make('banned_until')
                    ->label(__('Until'))
                    ->dateTime('M j, Y H:i')
                    ->placeholder(__('Permanent'))
                    ->description(fn (Ban $r): ?string => $r->banned_until && $r->isInForce() ? $r->banned_until->diffForHumans() : null)
                    ->sortable(),

                TextColumn::make('bannedBy.name')
                    ->label(__('Banned by'))
                    ->placeholder('—')
                    ->description(fn (Ban $r): ?string => $r->created_at?->format('M j, Y H:i')),

                TextColumn::make('liftedBy.name')
                    ->label(__('Lifted by'))
                    ->placeholder('—')
                    ->description(fn (Ban $r): ?string => $r->lift_reason)
                    ->toggleable(),

                TextColumn::make('user.type')
                    ->label(__('Account'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => ucfirst((string) $state))
                    ->placeholder(__('Phone only'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('category')->label(__('Category'))->options(Ban::CATEGORIES),
                SelectFilter::make('type')->label(__('Type'))->options([
                    'temporary' => __('Temporary'),
                    'permanent' => __('Permanent'),
                ]),
            ])
            ->recordActions([
                Action::make('lift')
                    ->label(__('Lift ban'))
                    ->icon('heroicon-o-lock-open')
                    ->color('success')
                    ->visible(fn (Ban $r): bool => $r->isInForce() && static::allowed('edit'))
                    ->requiresConfirmation()
                    ->modalHeading(fn (Ban $r): string => __('Lift the ban on :name?', ['name' => $r->name ?: $r->phone]))
                    ->modalDescription(__('They can sign in again straight away. The ban stays in the history.'))
                    ->schema([
                        Textarea::make('lift_reason')
                            ->label(__('Why is the ban being lifted?'))
                            ->required()
                            ->rows(3)
                            ->maxLength(1000),
                    ])
                    ->action(function (Ban $r, array $data): void {
                        $r->update([
                            'lifted_at' => now(),
                            'lifted_by' => Auth::id(),
                            'lift_reason' => $data['lift_reason'],
                        ]);

                        Notification::make()->title(__('Ban lifted'))->success()->send();
                    }),

                Action::make('extend')
                    ->label(__('Change end'))
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->visible(fn (Ban $r): bool => $r->isInForce() && static::allowed('edit'))
                    ->schema([
                        DateTimePicker::make('banned_until')
                            ->label(__('Banned until (empty = permanent)'))
                            ->seconds(false)
                            ->minDate(now()),
                    ])
                    ->fillForm(fn (Ban $r): array => ['banned_until' => $r->banned_until])
                    ->action(function (Ban $r, array $data): void {
                        $r->update(['banned_until' => $data['banned_until'] ?? null]);
                        Notification::make()->title(__('Ban updated'))->success()->send();
                    }),
            ])
            ->recordUrl(null);

        \App\Filament\Support\TableExportHelper::attach($table, 'Bans');

        return $table;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBans::route('/'),
            'create' => CreateBan::route('/create'),
        ];
    }
}
