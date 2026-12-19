<?php

namespace App\Filament\Pages;

use App\Filament\Support\AdActions;
use App\Filament\Support\DnsActions;
use App\Services\ActiveDirectory;
use App\Services\DnsRecord;
use App\Services\DnsZones;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Throwable;

/** DNS zones and records stored in Active Directory. */
class Dns extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-globe-alt';

    protected static string | \UnitEnum | null $navigationGroup = 'Domain';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'DNS';

    protected static ?string $title = 'DNS';

    protected static ?string $slug = 'dns';

    protected string $view = 'filament.pages.dns';

    /** GUID of the opened zone; empty is the zone of the domain. */
    #[Url]
    public string $zone = '';

    private ?string $error = null;

    public static function canAccess(): bool
    {
        // "View:Dns" is the permission Shield generates for this page.
        return AdActions::canManage() || (bool) auth()->user()?->can('View:Dns');
    }

    public function boot(): void
    {
        // Livewire updates do not pass through the page's mount time check.
        abort_unless(static::canAccess(), 403);
        $this->currentZone();
    }

    /** The opened zone, or the zone of the domain when it does not exist. Null without any zone. */
    public function currentZone(): ?array
    {
        $zones = collect($this->zones());
        $zone = $zones->firstWhere('guid', $this->zone)
            ?? $zones->first(fn (array $zone) => ! str_starts_with($zone['name'], '_'))
            ?? $zones->first();
        $this->zone = $zone['guid'] ?? '';

        return $zone;
    }

    private function zones(): array
    {
        return $this->attempt(fn () => app(DnsZones::class)->zones());
    }

    /** Read from the directory; the page shows the reason when that is not possible. */
    private function attempt(\Closure $read): array
    {
        if ($this->error !== null) {
            return [];
        }
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);
            $this->error = ActiveDirectory::explain($e);

            return [];
        }
    }

    public function openZone(string $guid): void
    {
        $this->zone = $guid;
        $this->currentZone();
        $this->deselectAllTableRecords();
        $this->resetTable();
    }

    public function reload(): void
    {
        app(ActiveDirectory::class)->flush();
        $this->error = null;
        $this->flushCachedTableRecords();
    }

    protected function getHeaderActions(): array
    {
        $dns = new DnsActions;

        return [
            Action::make('reload')->label('Refresh')->icon('heroicon-o-arrow-path')->color('gray')->action(fn () => $this->reload()),
            $dns->createZone(),
            ActionGroup::make([$dns->editZone(), $dns->deleteZone()])->label('Zone actions'),
        ];
    }

    protected function getViewData(): array
    {
        $current = $this->currentZone();
        $zones = collect($this->zones());
        // Read the records first, as that can fail too.
        $current && $this->getTableRecords();

        return [
            'error' => $this->error,
            'current' => $current,
            'groups' => array_filter([
                'Forward lookup zones' => $zones->where('reverse', false)->all(),
                'Reverse lookup zones' => $zones->where('reverse', true)->all(),
            ]),
        ];
    }

    private function rows(): Collection
    {
        $zone = $this->currentZone();

        return collect($zone ? $this->attempt(fn () => app(DnsZones::class)->records($zone['guid'])) : [])->keyBy('key');
    }

    public function table(Table $table): Table
    {
        $dns = new DnsActions;

        return $table
            ->heading(fn () => $this->currentZone()['name'] ?? null)
            ->description(fn () => ($zone = $this->currentZone()) ? implode(' · ', array_filter([
                $zone['type'],
                $zone['scope'],
                $zone['editable'] ? 'Dynamic updates: '.strtolower(DnsZones::UPDATES[$zone['updates']] ?? 'unknown') : null,
                $zone['aging'] ? 'Aging is on' : null,
                $zone['masters'] ? 'Master servers: '.implode(', ', $zone['masters']) : null,
            ])) : null)
            ->records(function (?string $search, ?array $filters, ?string $sortColumn, ?string $sortDirection, int $page, int | string $recordsPerPage) {
                $rows = $this->rows();
                if (filled($search)) {
                    $rows = $rows->filter(fn (array $row) => mb_stripos("{$row['fqdn']} {$row['type']} {$row['data']} {$row['address']}", trim($search)) !== false);
                }
                if ($types = $filters['type']['values'] ?? []) {
                    $rows = $rows->whereIn('type', $types);
                }
                if ($sortColumn) {
                    $rows = $rows->sortBy($sortColumn, SORT_NATURAL | SORT_FLAG_CASE, $sortDirection === 'desc');
                }
                $perPage = $recordsPerPage === 'all' ? max(1, $rows->count()) : (int) $recordsPerPage;

                return new LengthAwarePaginator($rows->forPage($page, $perPage), $rows->count(), $perPage, $page);
            })
            // A selection can span several pages.
            ->resolveSelectedRecordsUsing(fn (array $keys) => $this->rows()->only($keys))
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->wrap()
                    ->extraAttributes(['class' => 'min-w-32 wrap-anywhere'])
                    ->description(fn (array $record) => $record['address'])
                    ->tooltip(fn (array $record) => $record['fqdn']),
                TextColumn::make('type')->badge()->sortable(),
                TextColumn::make('data')->searchable()->sortable()->wrap()->copyable()->copyMessage('Copied')
                    // Long keys have no spaces to break at.
                    ->extraAttributes(['class' => 'min-w-48 wrap-anywhere']),
                TextColumn::make('ttl')->label('TTL')->sortable()->suffix(' s'),
                TextColumn::make('refreshed')->label('Last refreshed')->sortable()->placeholder('Static')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->multiple()->options(array_combine(array_keys(DnsRecord::TYPES), array_keys(DnsRecord::TYPES))),
            ])
            ->headerActions([$dns->createRecord()])
            ->recordActions([$dns->editRecord()->iconButton(), $dns->deleteRecord()->iconButton()])
            ->toolbarActions([$dns->deleteRecords()])
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading('No records')
            ->emptyStateIcon('heroicon-o-globe-alt');
    }
}
