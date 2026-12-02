<?php

namespace App\Filament\Resources\EqubPayments\Pages;

use App\Enums\EqubPaymentMethod;
use App\Enums\EqubPaymentStatus;
use App\Filament\Resources\EqubPayments\EqubPaymentResource;
use App\Models\EqubMembership;
use App\Models\Member;
use App\Services\Payments\ManualTopUpService;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Create Equb Payment — record money received from a member and divide it
 * across the Equbs they pay for.
 *
 *   1. Pick the member (name or phone).
 *   2. Type what they paid. Every Equb they pay for is listed with what it
 *      takes per round and what is overdue, and the amount is divided for
 *      you: debt first, then rounds ahead. Change any line by hand.
 *   3. Say how the money came (bank or Manual top-up), the Ref No on the
 *      slip/transfer, and the Reason it is being entered by hand.
 *
 * The page refuses anything that does not add up — a split that is short or
 * over, or a line that is not a whole number of rounds — so the books always
 * match the money. See ManualTopUpService.
 */
class CreateEqubPayment extends CreateRecord
{
    protected static string $resource = EqubPaymentResource::class;

    protected static bool $canCreateAnother = true;

    public function getTitle(): string
    {
        return __('Create Equb Payment');
    }

    public function getSubheading(): ?string
    {
        return __('Record money received from a member. One amount can be divided across every Equb they pay for.');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make(__('1 · Member and amount'))
                    ->icon('heroicon-o-user-circle')
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        Select::make('member_id')
                            ->label(__('Member'))
                            ->helperText(__('Search by name or phone. Their own Equbs and the places they pay for others are listed below.'))
                            ->searchable()
                            ->required()
                            ->live()
                            ->getSearchResultsUsing(fn (string $search): array => app(ManualTopUpService::class)->searchMembers($search))
                            ->getOptionLabelUsing(fn ($value): string => app(ManualTopUpService::class)->memberLabel(Member::with('user')->find($value)))
                            ->afterStateUpdated(fn (Get $get, Set $set) => self::divide($get, $set))
                            ->columnSpanFull(),

                        TextInput::make('total_amount')
                            ->label(__('Amount received'))
                            ->numeric()
                            ->minValue(0.01)
                            ->prefix('ETB')
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Get $get, Set $set) => self::divide($get, $set))
                            ->helperText(__('The whole amount the member gave. It is divided across their Equbs below.')),

                        DateTimePicker::make('received_at')
                            ->label(__('Received on'))
                            ->default(now())
                            ->required()
                            ->seconds(false)
                            ->helperText(__('When the money arrived. Each round is still dated to the round it pays.')),
                    ]),

                Section::make(__('Summary'))
                    ->icon('heroicon-o-calculator')
                    ->columnSpan(1)
                    ->schema([
                        Html::make(fn (Get $get): HtmlString => self::summaryHtml($get)),
                    ]),

                Section::make(__('2 · Divide across Equbs'))
                    ->icon('heroicon-o-squares-2x2')
                    ->description(__('Each Equb takes whole rounds. Overdue rounds are filled first, then rounds ahead.'))
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => filled($get('member_id')))
                    ->headerActions([
                        Action::make('autoDivide')
                            ->label(__('Divide automatically'))
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->action(fn (Get $get, Set $set) => self::divide($get, $set)),
                        Action::make('clearSplit')
                            ->label(__('Clear'))
                            ->icon('heroicon-o-x-mark')
                            ->color('gray')
                            ->action(function (Get $get, Set $set): void {
                                $rows = collect($get('allocations') ?? [])
                                    ->map(fn (array $r): array => [...$r, 'amount' => 0])
                                    ->all();
                                $set('allocations', $rows);
                            }),
                    ])
                    ->schema([
                        Repeater::make('allocations')
                            ->hiddenLabel()
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->live()
                            ->columns(12)
                            ->itemLabel(fn (array $state): ?string => self::rowTitle($state))
                            ->schema([
                                Hidden::make('membership_id'),
                                Html::make(fn (Get $get): HtmlString => self::rowHtml($get('membership_id')))
                                    ->columnSpan(8),
                                TextInput::make('amount')
                                    ->label(__('Amount for this Equb'))
                                    ->numeric()
                                    ->minValue(0)
                                    ->prefix('ETB')
                                    ->live(onBlur: true)
                                    ->default(0)
                                    ->helperText(fn (Get $get): ?string => self::roundsHint($get('membership_id'), $get('amount')))
                                    ->columnSpan(4),
                            ])
                            ->default([]),
                    ]),

                Section::make(__('3 · How the money came'))
                    ->icon('heroicon-o-banknotes')
                    ->columnSpanFull()
                    ->columns(3)
                    ->schema([
                        Select::make('payment_method')
                            ->label(__('Payment method'))
                            ->options(collect(EqubPaymentMethod::adminSelectable())->mapWithKeys(
                                fn (EqubPaymentMethod $m): array => [$m->value => $m->label()]
                            )->all())
                            ->default(EqubPaymentMethod::Manual->value)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set): void {
                                if ($state === EqubPaymentMethod::Manual->value) {
                                    $set('status', EqubPaymentStatus::Paid->value);
                                }
                            })
                            ->helperText(fn (Get $get): string => $get('payment_method') === EqubPaymentMethod::Manual->value
                                ? __('Money handed over or transferred outside the app. It is credited straight away.')
                                : __('Bank payment. Mark it Paid only once you have seen it on the bank statement.')),

                        ToggleButtons::make('status')
                            ->label(__('Status'))
                            ->inline()
                            ->options([
                                EqubPaymentStatus::Paid->value => __('Paid — money received'),
                                EqubPaymentStatus::Pending->value => __('Pending'),
                            ])
                            ->colors([
                                EqubPaymentStatus::Paid->value => 'success',
                                EqubPaymentStatus::Pending->value => 'warning',
                            ])
                            ->icons([
                                EqubPaymentStatus::Paid->value => 'heroicon-o-check-circle',
                                EqubPaymentStatus::Pending->value => 'heroicon-o-clock',
                            ])
                            ->default(EqubPaymentStatus::Paid->value)
                            ->disableOptionWhen(fn (string $value, Get $get): bool => $value === EqubPaymentStatus::Pending->value
                                && $get('payment_method') === EqubPaymentMethod::Manual->value)
                            ->required()
                            ->live(),

                        TextInput::make('ref_no')
                            ->label(__('Ref No'))
                            ->placeholder(__('Bank slip, transfer or receipt number'))
                            ->maxLength(100)
                            ->required(fn (Get $get): bool => $get('status') === EqubPaymentStatus::Paid->value)
                            ->helperText(__('Required when the money is marked Paid. Saved on every round of this payment.')),

                        Textarea::make('reason')
                            ->label(__('Reason'))
                            ->placeholder(__('e.g. Member paid cash at the office for both Equbs; transfer to company account on 2 Dec'))
                            ->rows(3)
                            ->maxLength(1000)
                            ->required()
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    // ------------------------------------------------------------------
    // Saving
    // ------------------------------------------------------------------

    protected function handleRecordCreation(array $data): Model
    {
        $service = app(ManualTopUpService::class);

        try {
            // One summary line in the Activity log (below) instead of one per
            // row: a 100 ETB top-up can be a dozen rounds.
            $payments = \App\Support\Audit\ActivityLogger::quietly(fn () => $service->record(
                memberId: (int) $data['member_id'],
                total: (float) $data['total_amount'],
                allocations: array_values($data['allocations'] ?? []),
                method: EqubPaymentMethod::from($data['payment_method']),
                status: EqubPaymentStatus::from($data['status']),
                refNo: filled($data['ref_no'] ?? null) ? trim($data['ref_no']) : null,
                reason: trim((string) $data['reason']),
                recordedBy: Auth::id(),
            ));
        } catch (ValidationException $e) {
            Notification::make()
                ->title(__('Payment not saved'))
                ->body(collect($e->errors())->flatten()->first())
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
        }

        $equbs = $payments->pluck('equb_membership_id')->unique()->count();

        app(\App\Support\Audit\ActivityLogger::class)->log(
            action: 'created',
            event: 'payment.topup',
            subject: $payments->first(),
            description: sprintf(
                'Recorded %s ETB from %s across %d Equb(s), %d round(s). Method: %s. Status: %s. Ref No: %s. Reason: %s',
                number_format((float) $data['total_amount'], 2),
                $service->memberLabel(Member::with('user')->find($data['member_id'])),
                $equbs,
                $payments->count(),
                EqubPaymentMethod::from($data['payment_method'])->label(),
                $data['status'],
                $data['ref_no'] ?: '—',
                $data['reason'],
            ),
            amount: (float) $data['total_amount'],
        );

        return $payments->first();
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title(__('Payment recorded'))
            ->body(__('The amount was divided across the selected Equbs, one row per round.'));
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    // ------------------------------------------------------------------
    // Helpers for the form
    // ------------------------------------------------------------------

    /** Re-run the automatic division for the current member and amount. */
    protected static function divide(Get $get, Set $set): void
    {
        $memberId = (int) $get('member_id');

        if ($memberId <= 0) {
            $set('allocations', []);

            return;
        }

        $rows = app(ManualTopUpService::class)->suggest($memberId, (float) $get('total_amount'));

        // Keyed by a stable string so Livewire keeps each row's state.
        $keyed = [];
        foreach ($rows as $row) {
            $keyed['m'.$row['membership_id']] = $row;
        }

        $set('allocations', $keyed);
    }

    /** @var array<int, array<string, mixed>> per-request cache */
    protected static array $described = [];

    protected static function describe($membershipId): ?array
    {
        $id = (int) $membershipId;

        if ($id <= 0) {
            return null;
        }

        if (! array_key_exists($id, self::$described)) {
            $membership = EqubMembership::with(['equbGroup.package', 'sponsor'])->find($id);
            self::$described[$id] = $membership ? app(ManualTopUpService::class)->describe($membership) : null;
        }

        return self::$described[$id];
    }

    protected static function rowTitle(array $state): ?string
    {
        $d = self::describe($state['membership_id'] ?? null);

        return $d ? $d['equb'].($d['for'] ? ' — '.__('for').' '.$d['for'] : '') : null;
    }

    protected static function rowHtml($membershipId): HtmlString
    {
        $d = self::describe($membershipId);

        if (! $d) {
            return new HtmlString('');
        }

        $cycle = match ($d['cycle_days']) {
            1 => __('per day'),
            7 => __('per week'),
            30, 31 => __('per month'),
            default => __('every :n days', ['n' => $d['cycle_days']]),
        };

        $overdue = $d['overdue_rounds'] > 0
            ? '<span style="color:#dc2626;font-weight:600">'.e($d['overdue_rounds'].' '.__('overdue').' · '.number_format($d['overdue_amount'], 2).' ETB').'</span>'
            : '<span style="color:#16a34a;font-weight:600">'.e(__('Up to date')).'</span>';

        $chips = [
            '<b>'.e(number_format($d['contribution'], 2)).' ETB</b> '.e($cycle),
            $overdue,
            e($d['open_rounds'].' '.__('rounds left')),
            e(__('Next round').': '.($d['next_round'] ?? '—')),
            e(__('Paid so far').': '.number_format($d['paid_total'], 2).' ETB'),
        ];

        $package = $d['package'] ? '<span style="opacity:.7"> · '.e($d['package']).'</span>' : '';

        return new HtmlString(
            '<div style="line-height:1.6">'
            .'<div style="font-size:15px;font-weight:700">'.e($d['equb']).$package.'</div>'
            .($d['for'] ? '<div style="font-size:12px;opacity:.75">'.e(__('Held for').' '.$d['for']).'</div>' : '')
            .'<div style="font-size:13px;margin-top:4px;display:flex;flex-wrap:wrap;gap:6px 14px">'
            .implode('', array_map(fn (string $c): string => '<span>'.$c.'</span>', $chips))
            .'</div></div>'
        );
    }

    protected static function roundsHint($membershipId, $amount): ?string
    {
        $d = self::describe($membershipId);
        $amount = (float) $amount;

        if (! $d || $d['contribution'] <= 0 || $amount <= 0) {
            return null;
        }

        $rounds = $amount / $d['contribution'];

        if (abs($rounds - round($rounds)) > 0.0001) {
            return '⚠ '.__('Not a whole number of rounds (:a ETB each)', ['a' => number_format($d['contribution'], 2)]);
        }

        $rounds = (int) round($rounds);

        if ($rounds > $d['open_rounds']) {
            return '⚠ '.__('Only :n rounds left in this Equb', ['n' => $d['open_rounds']]);
        }

        return '✓ '.trans_choice(':count round|:count rounds', $rounds, ['count' => $rounds]);
    }

    protected static function summaryHtml(Get $get): HtmlString
    {
        $total = round((float) $get('total_amount'), 2);
        $rows = collect($get('allocations') ?? []);
        $allocated = round((float) $rows->sum(fn ($r) => (float) ($r['amount'] ?? 0)), 2);
        $left = round($total - $allocated, 2);
        $equbs = $rows->filter(fn ($r) => (float) ($r['amount'] ?? 0) > 0)->count();
        $rounds = $rows->sum(function ($r): int {
            $d = self::describe($r['membership_id'] ?? null);

            return $d && $d['contribution'] > 0 ? (int) floor(((float) ($r['amount'] ?? 0)) / $d['contribution'] + 0.0001) : 0;
        });

        [$color, $label] = match (true) {
            $total <= 0 => ['#6b7280', __('Enter the amount received')],
            abs($left) < 0.01 => ['#16a34a', __('Fully divided — ready to save')],
            $left > 0 => ['#d97706', number_format($left, 2).' ETB '.__('not divided yet')],
            default => ['#dc2626', number_format(abs($left), 2).' ETB '.__('more than received')],
        };

        $line = fn (string $k, string $v, string $style = ''): string => '<div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px dashed rgba(127,127,127,.25)">'
            .'<span style="opacity:.75">'.e($k).'</span><span style="font-weight:700;'.$style.'">'.e($v).'</span></div>';

        return new HtmlString(
            '<div style="font-size:14px">'
            .$line(__('Received'), number_format($total, 2).' ETB')
            .$line(__('Divided'), number_format($allocated, 2).' ETB')
            .$line(__('Equbs'), (string) $equbs)
            .$line(__('Rounds'), (string) $rounds)
            .'<div style="margin-top:10px;padding:8px 10px;border-radius:8px;background:'.$color.'1a;color:'.$color.';font-weight:700;text-align:center">'
            .e($label).'</div></div>'
        );
    }
}
