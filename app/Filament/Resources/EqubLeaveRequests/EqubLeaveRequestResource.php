<?php

namespace App\Filament\Resources\EqubLeaveRequests;

use App\Filament\Resources\EqubLeaveRequests\Pages\ListEqubLeaveRequests;
use App\Models\EqubLeaveRequest;
use App\Services\Equb\EqubLeaveService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Admin → Equb → Leave requests.
 *
 * Members who have paid into an Equb but not won can ask to leave from the
 * app. Each request waits here. Approving cancels the place and records the
 * refund (what they paid less the company fee); rejecting keeps them in, and
 * they carry on paying as before.
 */
class EqubLeaveRequestResource extends Resource
{
    protected static ?string $model = EqubLeaveRequest::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-right-start-on-rectangle';

    protected static ?int $navigationSort = 31;

    public static function getNavigationLabel(): string
    {
        return __('filament.leave_request.nav');
    }

    public static function getModelLabel(): string
    {
        return __('filament.leave_request.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('filament.leave_request.nav');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav.equb');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = EqubLeaveRequest::pending()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'membership.member.user',
            'membership.sponsor.user',
            'equbGroup.parentGroup',
            'reviewer',
        ]);
    }

    public static function table(Table $table): Table
    {
        $money = fn ($state): string => number_format((float) $state, 2).' ETB';

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),

                TextColumn::make('member')
                    ->label(__('filament.leave_request.member'))
                    ->state(fn (EqubLeaveRequest $r): string => $r->membership?->displayName() ?? '—')
                    ->description(fn (EqubLeaveRequest $r): ?string => $r->membership?->payerUser()?->phone)
                    ->searchable(query: fn (Builder $q, string $search): Builder => $q->whereHas(
                        'membership.member',
                        fn (Builder $m) => $m->where('full_name', 'like', "%{$search}%")
                    )),

                TextColumn::make('equbGroup.name')
                    ->label(__('filament.leave_request.equb'))
                    ->description(fn (EqubLeaveRequest $r): ?string => $r->equbGroup?->parentGroup?->name)
                    ->searchable(),

                TextColumn::make('paid_amount')
                    ->label(__('filament.leave_request.paid'))
                    ->formatStateUsing($money)
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('fee_amount')
                    ->label(__('filament.leave_request.fee'))
                    ->formatStateUsing(fn ($state, EqubLeaveRequest $r): string => number_format((float) $state, 2)
                        .' ('.rtrim(rtrim(number_format((float) $r->fee_percent, 2), '0'), '.').'%)')
                    ->alignEnd()
                    ->color('danger'),

                TextColumn::make('refund_amount')
                    ->label(__('filament.leave_request.refund'))
                    ->formatStateUsing($money)
                    ->weight('bold')
                    ->color('success')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('filament.leave_request.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('filament.leave_request.status_'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        EqubLeaveRequest::STATUS_PENDING => 'warning',
                        EqubLeaveRequest::STATUS_APPROVED => 'success',
                        EqubLeaveRequest::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('reason')
                    ->label(__('filament.leave_request.reason'))
                    ->limit(40)
                    ->tooltip(fn (EqubLeaveRequest $r): ?string => $r->reason)
                    ->toggleable(),

                TextColumn::make('created_at')
                    ->label(__('filament.leave_request.requested_at'))
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                TextColumn::make('reviewer.name')
                    ->label(__('filament.leave_request.reviewed_by'))
                    ->description(fn (EqubLeaveRequest $r): ?string => $r->reviewed_at?->format('d M Y H:i'))
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('refund_reference')
                    ->label(__('filament.leave_request.refund_reference'))
                    ->placeholder('—')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('filament.leave_request.status'))
                    ->options([
                        EqubLeaveRequest::STATUS_PENDING => __('filament.leave_request.status_pending'),
                        EqubLeaveRequest::STATUS_APPROVED => __('filament.leave_request.status_approved'),
                        EqubLeaveRequest::STATUS_REJECTED => __('filament.leave_request.status_rejected'),
                    ])
                    ->default(EqubLeaveRequest::STATUS_PENDING),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label(__('filament.leave_request.approve'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->button()
                    ->visible(fn (EqubLeaveRequest $r): bool => $r->isPending() && static::canReview())
                    ->modalHeading(__('filament.leave_request.approve_heading'))
                    ->modalDescription(fn (EqubLeaveRequest $r): string => __('filament.leave_request.approve_description', [
                        'name' => $r->membership?->displayName() ?? '',
                        'paid' => number_format((float) $r->paid_amount, 2),
                        'fee' => number_format((float) $r->fee_amount, 2),
                        'refund' => number_format((float) $r->refund_amount, 2),
                    ]))
                    ->schema([
                        TextInput::make('refund_reference')
                            ->label(__('filament.leave_request.refund_reference'))
                            ->helperText(__('filament.leave_request.refund_reference_helper'))
                            ->maxLength(120),
                        Textarea::make('admin_note')
                            ->label(__('filament.leave_request.admin_note'))
                            ->rows(2)
                            ->maxLength(1000),
                    ])
                    ->action(function (EqubLeaveRequest $record, array $data): void {
                        $result = app(EqubLeaveService::class)->approve(
                            $record,
                            Auth::id(),
                            $data['admin_note'] ?? null,
                            $data['refund_reference'] ?? null,
                        );

                        Notification::make()
                            ->title($result['message'])
                            ->{$result['success'] ? 'success' : 'danger'}()
                            ->send();
                    }),

                Action::make('reject')
                    ->label(__('filament.leave_request.reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->button()
                    ->outlined()
                    ->visible(fn (EqubLeaveRequest $r): bool => $r->isPending() && static::canReview())
                    ->modalHeading(__('filament.leave_request.reject_heading'))
                    ->schema([
                        Textarea::make('admin_note')
                            ->label(__('filament.leave_request.reject_reason'))
                            ->helperText(__('filament.leave_request.reject_reason_helper'))
                            ->required()
                            ->rows(2)
                            ->maxLength(1000),
                    ])
                    ->action(function (EqubLeaveRequest $record, array $data): void {
                        $result = app(EqubLeaveService::class)->reject($record, Auth::id(), $data['admin_note'] ?? null);

                        Notification::make()
                            ->title($result['message'])
                            ->{$result['success'] ? 'success' : 'danger'}()
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEqubLeaveRequests::route('/'),
        ];
    }

    protected static function allowed(): bool
    {
        return Auth::check()
            && (Auth::user()->hasRole('Super Admin') || Auth::user()->can('equb-memberships.index'));
    }

    protected static function canReview(): bool
    {
        return Auth::check()
            && (Auth::user()->hasRole('Super Admin') || Auth::user()->can('equb-memberships.edit'));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::allowed();
    }

    public static function canViewAny(): bool
    {
        return static::allowed();
    }

    public static function canView(Model $record): bool
    {
        return static::allowed();
    }

    public static function canCreate(): bool
    {
        return false;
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
}
