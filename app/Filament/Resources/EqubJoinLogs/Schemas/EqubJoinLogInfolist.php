<?php

namespace App\Filament\Resources\EqubJoinLogs\Schemas;

use App\Enums\EqubPaymentStatus;
use App\Models\EqubJoinLog;
use App\Models\EqubMembership;
use App\Models\EqubPayment;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * One join, opened up: who the person is, how this place is doing today,
 * what else they are in, and every contribution paid into it.
 *
 * The top section is the frozen record (what was true at the moment of
 * joining). Everything below it is read live, so an analyst can see in one
 * screen whether the person who joined last month is still paying.
 */
class EqubJoinLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Joined'))
                ->description(__('Recorded at the moment of joining. Never changes.'))
                ->icon('heroicon-o-clipboard-document-check')
                ->columns(4)
                ->schema([
                    TextEntry::make('member_name')->label(__('Name'))->weight('bold')->placeholder('—'),
                    TextEntry::make('member_phone')->label(__('Phone'))->copyable()->placeholder('—'),
                    TextEntry::make('joined_at')->label(__('Joined'))->dateTime('M j, Y · H:i')
                        ->helperText(fn (EqubJoinLog $record): ?string => $record->joined_at?->diffForHumans()),
                    TextEntry::make('source')->label(__('From'))->badge()
                        ->formatStateUsing(fn (?string $state): string => EqubJoinLog::SOURCES[$state] ?? (string) $state),
                    TextEntry::make('equb_name')->label(__('Equb'))->placeholder('—'),
                    TextEntry::make('package_name')->label(__('Package'))->placeholder('—'),
                    TextEntry::make('contribution_amount')->label(__('Contribution'))->money('ETB'),
                    TextEntry::make('cycle')->label(__('Cycle'))->state(fn (EqubJoinLog $record): string => $record->cycleLabel()),
                    TextEntry::make('sponsor_name')->label(__('Added by'))->placeholder('—')
                        ->helperText(fn (EqubJoinLog $record): ?string => $record->sponsor_phone),
                    TextEntry::make('role')->label(__('Role'))->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => ucfirst((string) $state)),
                    TextEntry::make('is_group_equb')->label(__('Type'))
                        ->formatStateUsing(fn ($state): string => $state ? __('Group (Family) Equb') : __('Niya package')),
                    TextEntry::make('equb_membership_id')->label(__('Membership #'))->placeholder('—'),
                ]),

            Section::make(__('Payment standing today'))
                ->description(__('Live: rounds due by today against rounds actually paid.'))
                ->icon('heroicon-o-chart-bar')
                ->columns(4)
                ->schema([
                    TextEntry::make('health')->label(__('Standing'))->badge()
                        ->state(fn (EqubJoinLog $record): string => EqubJoinLog::HEALTH[$record->health()][0])
                        ->color(fn (EqubJoinLog $record): string => EqubJoinLog::HEALTH[$record->health()][1]),
                    TextEntry::make('progress')->label(__('Rounds paid'))
                        ->state(fn (EqubJoinLog $record): string => $record->paidRounds().' / '.($record->totalRounds() ?: '—')
                            .'  ('.$record->progressPercent().'%)'),
                    TextEntry::make('paid_total_display')->label(__('Total paid'))
                        ->state(fn (EqubJoinLog $record): float => $record->paidTotal())->money('ETB')->color('success'),
                    TextEntry::make('overdue_display')->label(__('Overdue'))
                        ->state(fn (EqubJoinLog $record): string => $record->overdueRounds() > 0
                            ? $record->overdueRounds().' '.__('rounds').' · '.number_format($record->overdueAmount(), 2).' ETB'
                            : __('Nothing overdue'))
                        ->color(fn (EqubJoinLog $record): string => $record->overdueRounds() > 0 ? 'danger' : 'success'),
                    TextEntry::make('rounds_due')->label(__('Rounds due so far'))
                        ->state(fn (EqubJoinLog $record): int => $record->roundsDue()),
                    TextEntry::make('remaining')->label(__('Left to pay (whole Equb)'))
                        ->state(fn (EqubJoinLog $record): ?float => $record->membership?->remaining_amount)
                        ->money('ETB')->placeholder('—'),
                    TextEntry::make('last_paid')->label(__('Last payment'))
                        ->state(fn (EqubJoinLog $record) => $record->last_paid_at
                            ?? $record->payments()->where('status', EqubPaymentStatus::Paid)->max('payment_date'))
                        ->dateTime('M j, Y')->placeholder(__('Never')),
                    TextEntry::make('membership_status')->label(__('Membership'))->badge()
                        ->state(function (EqubJoinLog $record): string {
                            $m = $record->membership;
                            if (! $m) {
                                return __('Removed');
                            }
                            $status = $m->status instanceof \BackedEnum ? $m->status->value : (string) $m->status;

                            return ucfirst($status).($m->has_won ? ' · '.__('Won') : '');
                        }),
                ]),

            Grid::make(2)->schema([
                Section::make(__('Person'))
                    ->icon('heroicon-o-user')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('member.full_name')->label(__('Full name'))->placeholder('—'),
                        TextEntry::make('member.gender')->label(__('Gender'))->placeholder('—')
                            ->formatStateUsing(fn ($state): string => ucfirst((string) $state)),
                        TextEntry::make('member.city')->label(__('City'))->placeholder('—'),
                        TextEntry::make('member.registered_via')->label(__('Registered via'))->placeholder('—')
                            ->formatStateUsing(fn ($state): string => ucfirst((string) ($state instanceof \BackedEnum ? $state->value : $state))),
                        TextEntry::make('member.registered_at')->label(__('Registered'))->date('M j, Y')->placeholder('—'),
                        TextEntry::make('member.user.last_login_at')->label(__('Last login'))->since()->placeholder(__('Never')),
                        TextEntry::make('agent')->label(__('Agent'))
                            ->state(fn (EqubJoinLog $record): ?string => $record->member?->agent?->user?->name)
                            ->placeholder(__('No agent')),
                        TextEntry::make('account')->label(__('Account'))->badge()
                            ->state(function (EqubJoinLog $record): string {
                                $user = $record->member?->user;
                                if (! $user) {
                                    return __('No account (held seat)');
                                }
                                if (method_exists($user, 'isBanned') && $user->isBanned()) {
                                    return __('Banned');
                                }

                                return $user->is_active ? __('Active') : __('Deactivated');
                            })
                            ->color(fn (string $state): string => match ($state) {
                                __('Active') => 'success',
                                __('Banned') => 'danger',
                                default => 'gray',
                            }),
                    ]),

                Section::make(__('All Equbs this person is in'))
                    ->icon('heroicon-o-rectangle-stack')
                    ->schema([
                        RepeatableEntry::make('other_memberships')
                            ->hiddenLabel()
                            ->state(fn (EqubJoinLog $record): array => $record->member_id
                                ? EqubMembership::query()
                                    ->with('equbGroup')
                                    ->where(fn ($q) => $q->where('member_id', $record->member_id)
                                        ->orWhere('sponsor_member_id', $record->member_id))
                                    ->latest('id')
                                    ->limit(20)
                                    ->get()
                                    ->map(fn (EqubMembership $m): array => [
                                        'equb' => ($m->equbGroup?->name ?? 'Equb #'.$m->equb_group_id)
                                            .($m->isResponsibilitySeat() ? ' · '.__('for').' '.$m->displayName() : ''),
                                        'amount' => (float) $m->contribution_amount,
                                        'status' => $m->status instanceof \BackedEnum ? $m->status->value : (string) $m->status,
                                    ])->all()
                                : [])
                            ->columns(3)
                            ->schema([
                                TextEntry::make('equb')->hiddenLabel()->weight('bold'),
                                TextEntry::make('amount')->hiddenLabel()->money('ETB'),
                                TextEntry::make('status')->hiddenLabel()->badge()
                                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
                            ])
                            ->placeholder(__('Only this Equb')),
                    ]),
            ])->columnSpanFull(),

            Section::make(__('Payment history for this place'))
                ->icon('heroicon-o-banknotes')
                ->collapsible()
                ->schema([
                    RepeatableEntry::make('payment_history')
                        ->hiddenLabel()
                        ->state(fn (EqubJoinLog $record): array => $record->payments()
                            ->latest('payment_date')
                            ->limit(50)
                            ->get()
                            ->map(fn (EqubPayment $p): array => [
                                'date' => $p->payment_date?->format('M j, Y'),
                                'amount' => (float) $p->amount,
                                'method' => $p->payment_method?->label() ?? '—',
                                'status' => $p->status?->value ?? '—',
                                'ref' => $p->ref_no ?: ($p->bank_reference ?: ($p->batch_reference ?: $p->reference)),
                            ])->all())
                        ->columns(5)
                        ->schema([
                            TextEntry::make('date')->label(__('For date')),
                            TextEntry::make('amount')->label(__('Amount'))->money('ETB'),
                            TextEntry::make('method')->label(__('Method')),
                            TextEntry::make('status')->label(__('Status'))->badge()
                                ->color(fn (string $state): string => match ($state) {
                                    'paid' => 'success',
                                    'pending' => 'warning',
                                    'failed' => 'danger',
                                    default => 'gray',
                                }),
                            TextEntry::make('ref')->label(__('Reference'))->placeholder('—')->copyable(),
                        ])
                        ->placeholder(__('No payments yet')),
                ]),
        ]);
    }
}
