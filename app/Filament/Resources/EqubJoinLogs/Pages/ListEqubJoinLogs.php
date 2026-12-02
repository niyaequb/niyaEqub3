<?php

namespace App\Filament\Resources\EqubJoinLogs\Pages;

use App\Filament\Resources\EqubJoinLogs\EqubJoinLogResource;
use App\Filament\Resources\EqubJoinLogs\Widgets\JoinLogOverview;
use App\Models\EqubJoinLog;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListEqubJoinLogs extends ListRecords
{
    protected static string $resource = EqubJoinLogResource::class;

    public function getTitle(): string
    {
        return __('User Analysis');
    }

    public function getSubheading(): ?string
    {
        return __('Every place ever taken in an Equb — who joined, from where, and whether they are still paying. Open a row for the full picture.');
    }

    protected function getHeaderWidgets(): array
    {
        return [
            JoinLogOverview::class,
        ];
    }

    /**
     * NOTE: Filament passes arguments to these closures BY NAME, so the
     * query argument must be called $query.
     */
    public function getTabs(): array
    {
        $count = fn (callable $scope): int => (int) rescue(fn () => $scope(EqubJoinLog::query())->count(), 0, false);

        $today = fn (Builder $query): Builder => $query->where('joined_at', '>=', now()->startOfDay());
        $week = fn (Builder $query): Builder => $query->where('joined_at', '>=', now()->subDays(7));
        $month = fn (Builder $query): Builder => $query->where('joined_at', '>=', now()->startOfMonth());
        $neverPaid = fn (Builder $query): Builder => $query
            ->whereHas('membership', fn (Builder $m): Builder => $m->where('status', 'active'))
            ->whereDoesntHave('payments', fn (Builder $p): Builder => $p->where('status', 'paid'));

        $tabs = [
            'all' => Tab::make(__('All'))->icon('heroicon-o-queue-list'),
            'today' => Tab::make(__('Today'))->badge($count($today))->modifyQueryUsing($today),
            'week' => Tab::make(__('7 days'))->badge($count($week))->modifyQueryUsing($week),
            'month' => Tab::make(__('This month'))->badge($count($month))->modifyQueryUsing($month),
            'never_paid' => Tab::make(__('Never paid'))
                ->icon('heroicon-o-exclamation-triangle')
                ->badge($count($neverPaid))
                ->badgeColor('danger')
                ->modifyQueryUsing($neverPaid),
        ];

        foreach (EqubJoinLog::SOURCES as $key => $label) {
            $scope = fn (Builder $query): Builder => $query->where('source', $key);
            $tabs['src_'.$key] = Tab::make(__($label))->badge($count($scope))->badgeColor('gray')->modifyQueryUsing($scope);
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download_excel')
                ->label(__('Download Excel'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->action(fn (): StreamedResponse => $this->downloadExcel()),
        ];
    }

    /**
     * The rows the table is showing right now — same search, same filters —
     * as an .xlsx file, newest first.
     *
     * Written with OpenSpout, which Filament already depends on, so this adds
     * nothing to composer.json. Rows are streamed from the database one at a
     * time, so a long log does not have to fit in memory.
     */
    public function downloadExcel(): StreamedResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'equb-join-log-');

        $writer = new Writer;
        $writer->openToFile($path);

        $writer->addRow(Row::fromValues([
            'Joined (date)',
            'Joined (time)',
            'Name',
            'Phone',
            'Equb',
            'Package',
            'Amount (ETB)',
            'Cycle',
            'From',
            'Added by',
            'Added by (phone)',
            'Group (Family) Equb',
            'Membership #',
            'Standing today',
            'Rounds paid',
            'Rounds due',
            'Total paid (ETB)',
            'Overdue (ETB)',
            'Last paid',
            'Agent',
            'City',
        ]));

        $query = ($this->getFilteredTableQuery() ?? EqubJoinLog::query())
            // The resource query already carries paid_count / paid_total /
            // last_paid_at (EqubJoinLogResource::getEloquentQuery()).
            ->reorder()
            ->orderByDesc('joined_at')
            ->orderByDesc('id');

        foreach ($query->cursor() as $log) {
            /** @var EqubJoinLog $log */
            $writer->addRow(Row::fromValues([
                $log->joined_at?->format('Y-m-d') ?? '',
                $log->joined_at?->format('H:i:s') ?? '',
                (string) $log->member_name,
                (string) $log->member_phone,
                (string) $log->equb_name,
                (string) $log->package_name,
                $log->contribution_amount !== null ? (float) $log->contribution_amount : '',
                $log->cycleLabel(),
                $log->sourceLabel(),
                (string) $log->sponsor_name,
                (string) $log->sponsor_phone,
                $log->is_group_equb ? 'Yes' : 'No',
                $log->equb_membership_id !== null ? (int) $log->equb_membership_id : '',
                EqubJoinLog::HEALTH[$log->health()][0],
                $log->paidRounds(),
                $log->roundsDue(),
                $log->paidTotal(),
                $log->overdueAmount(),
                $log->last_paid_at ? substr((string) $log->last_paid_at, 0, 10) : '',
                (string) ($log->member?->agent?->user?->name ?? ''),
                (string) ($log->member?->city ?? ''),
            ]));
        }

        $writer->close();

        // Streamed rather than sent as a file response so the temporary file
        // is removed as soon as it has been read, whatever Livewire does with
        // the response afterwards.
        return response()->streamDownload(
            function () use ($path): void {
                readfile($path);
                @unlink($path);
            },
            'equb-join-log-'.now()->format('Y-m-d_His').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }
}
