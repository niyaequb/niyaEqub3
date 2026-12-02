<?php

namespace App\Filament\Resources\AdminActivityLogs;

use App\Filament\Resources\AdminActivityLogs\Pages\ListAdminActivityLogs;
use App\Models\AdminActivityLog;
use App\Models\User;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * Admin → Audit & Security → Activity log.
 *
 * Everything every back-office user did on the admin website: who created,
 * changed or deleted what, who approved which money, who logged calls and
 * feedback, who banned whom, who signed in. One tab per role, so a manager
 * can read exactly what their call-center or finance staff did today.
 *
 * Read-only by design: nobody can edit or delete a line of it from the panel.
 */
class AdminActivityLogResource extends Resource
{
    protected static ?string $model = AdminActivityLog::class;

    protected static ?string $slug = 'activity-log';

    protected static ?int $navigationSort = 10;

    public static function getNavigationIcon(): ?string
    {
        return 'heroicon-o-finger-print';
    }

    public static function getNavigationLabel(): string
    {
        return __('Activity log');
    }

    public static function getModelLabel(): string
    {
        return __('activity');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Activity log');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Audit & Security');
    }

    protected static function allowed(): bool
    {
        return Auth::check()
            && (Auth::user()->hasRole('Super Admin') || Auth::user()->can('activity-logs.index'));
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

    public static function table(Table $table): Table
    {
        $table
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->poll('30s')
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('When'))
                    ->dateTime('M j, Y · H:i:s')
                    ->description(fn (AdminActivityLog $r): ?string => $r->created_at?->diffForHumans())
                    ->sortable(),

                TextColumn::make('user_name')
                    ->label(__('Who'))
                    ->weight('bold')
                    ->placeholder(__('Unknown'))
                    ->description(fn (AdminActivityLog $r): ?string => $r->role)
                    ->searchable(['user_name', 'user_phone']),

                TextColumn::make('action')
                    ->label(__('Action'))
                    ->badge()
                    ->formatStateUsing(fn (AdminActivityLog $r): string => $r->actionLabel())
                    ->color(fn (AdminActivityLog $r): string => $r->actionColor()),

                TextColumn::make('description')
                    ->label(__('What'))
                    ->wrap()
                    ->limit(140)
                    ->tooltip(fn (AdminActivityLog $r): ?string => $r->description)
                    ->description(fn (AdminActivityLog $r): ?string => $r->subject_type ? $r->subjectTypeLabel() : null)
                    ->searchable(['description', 'subject_label']),

                TextColumn::make('amount')
                    ->label(__('Money'))
                    ->money('ETB')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('ip')
                    ->label(__('IP'))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('url')
                    ->label(__('Page'))
                    ->limit(50)
                    ->tooltip(fn (AdminActivityLog $r): ?string => $r->url)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('user_id')
                    ->label(__('User'))
                    ->searchable()
                    ->options(fn (): array => User::query()
                        ->whereIn('type', ['admin', 'staff'])
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),

                SelectFilter::make('action')
                    ->label(__('Action'))
                    ->multiple()
                    ->options(collect(AdminActivityLog::ACTIONS)->map(fn (array $a): string => $a[0])->all()),

                SelectFilter::make('subject_type')
                    ->label(__('Record type'))
                    ->options(fn (): array => AdminActivityLog::query()
                        ->whereNotNull('subject_type')
                        ->distinct()
                        ->pluck('subject_type')
                        ->mapWithKeys(fn (string $t): array => [$t => (new AdminActivityLog(['subject_type' => $t]))->subjectTypeLabel()])
                        ->sort()
                        ->all()),

                Filter::make('money_only')
                    ->label(__('Only actions involving money'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('amount')),

                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('from')->label(__('From')),
                        DatePicker::make('until')->label(__('Until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $d): Builder => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn (Builder $q, $d): Builder => $q->whereDate('created_at', '<=', $d)))
                    ->indicateUsing(function (array $data): array {
                        $out = [];
                        if ($data['from'] ?? null) {
                            $out['from'] = __('From').' '.$data['from'];
                        }
                        if ($data['until'] ?? null) {
                            $out['until'] = __('Until').' '.$data['until'];
                        }

                        return $out;
                    }),
            ])
            ->recordActions([
                ViewAction::make()->label(__('Details'))->slideOver()->modalWidth('3xl'),
            ])
            ->recordUrl(null);

        \App\Filament\Support\TableExportHelper::attach($table, 'Admin Activity Log');

        return $table;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Who and when'))
                ->columns(3)
                ->schema([
                    TextEntry::make('user_name')->label(__('User'))->weight('bold')->placeholder('—'),
                    TextEntry::make('role')->label(__('Role'))->placeholder('—'),
                    TextEntry::make('user_phone')->label(__('Phone'))->placeholder('—'),
                    TextEntry::make('created_at')->label(__('When'))->dateTime('M j, Y · H:i:s'),
                    TextEntry::make('ip')->label(__('IP address'))->placeholder('—'),
                    TextEntry::make('method')->label(__('Request'))->placeholder('—'),
                    TextEntry::make('user_agent')->label(__('Browser'))->placeholder('—')->columnSpanFull(),
                    TextEntry::make('url')->label(__('Page'))->placeholder('—')->columnSpanFull(),
                ]),
            Section::make(__('What happened'))
                ->columns(3)
                ->schema([
                    TextEntry::make('action')->label(__('Action'))->badge()
                        ->formatStateUsing(fn (AdminActivityLog $r): string => $r->actionLabel())
                        ->color(fn (AdminActivityLog $r): string => $r->actionColor()),
                    TextEntry::make('event')->label(__('Event'))->placeholder('—'),
                    TextEntry::make('amount')->label(__('Money'))->money('ETB')->placeholder('—'),
                    TextEntry::make('subject_label')->label(__('Record'))->placeholder('—')->columnSpanFull(),
                    TextEntry::make('description')->label(__('Description'))->placeholder('—')->columnSpanFull(),
                ]),
            Section::make(__('Changes'))
                ->schema([
                    Html::make(fn (AdminActivityLog $record): HtmlString => static::changesHtml($record->changes)),
                ]),
        ]);
    }

    protected static function changesHtml(?array $changes): HtmlString
    {
        if (blank($changes)) {
            return new HtmlString('<p style="opacity:.6">'.e(__('No field changes recorded.')).'</p>');
        }

        $rows = '';
        $isSnapshot = isset($changes['attributes']) && is_array($changes['attributes']);

        if ($isSnapshot) {
            foreach ($changes['attributes'] as $field => $value) {
                $rows .= '<tr><td style="padding:6px 10px;font-weight:600">'.e($field).'</td>'
                    .'<td style="padding:6px 10px" colspan="2">'.e(is_scalar($value) || $value === null ? (string) ($value ?? '—') : json_encode($value)).'</td></tr>';
            }
            $head = '<tr><th style="text-align:left;padding:6px 10px">'.e(__('Field')).'</th><th style="text-align:left;padding:6px 10px" colspan="2">'.e(__('Value')).'</th></tr>';
        } else {
            foreach ($changes as $field => $pair) {
                $old = is_array($pair) ? ($pair['old'] ?? null) : null;
                $new = is_array($pair) ? ($pair['new'] ?? null) : $pair;
                $rows .= '<tr><td style="padding:6px 10px;font-weight:600">'.e($field).'</td>'
                    .'<td style="padding:6px 10px;color:#dc2626;text-decoration:line-through">'.e((string) ($old ?? '—')).'</td>'
                    .'<td style="padding:6px 10px;color:#16a34a;font-weight:600">'.e((string) ($new ?? '—')).'</td></tr>';
            }
            $head = '<tr><th style="text-align:left;padding:6px 10px">'.e(__('Field')).'</th><th style="text-align:left;padding:6px 10px">'.e(__('Before')).'</th><th style="text-align:left;padding:6px 10px">'.e(__('After')).'</th></tr>';
        }

        return new HtmlString('<div style="overflow-x:auto"><table style="width:100%;font-size:13px;border-collapse:collapse">'
            .'<thead style="border-bottom:1px solid rgba(127,127,127,.3)">'.$head.'</thead><tbody>'.$rows.'</tbody></table></div>');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdminActivityLogs::route('/'),
        ];
    }
}
