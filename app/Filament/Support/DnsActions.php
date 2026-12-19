<?php

namespace App\Filament\Support;

use App\Filament\Pages\Dns;
use App\Services\ActiveDirectory;
use App\Services\DnsZones;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\In;
use InvalidArgumentException;
use Throwable;

/** Operations of the DNS page as Filament actions. They work on the opened zone. */
class DnsActions
{
    private static function dns(): DnsZones
    {
        return app(DnsZones::class);
    }

    // ----------------------------------------------------------------- Zones

    public function createZone(): Action
    {
        return $this->make('createZone', 'New zone', 'heroicon-o-plus')
            ->modalWidth('2xl')
            ->fillForm(['kind' => 'forward', 'scope' => 'domain', 'updates' => 2])
            ->schema([
                Radio::make('kind')->label('Lookup zone')->required()->live()->inline()->options([
                    'forward' => 'Forward (names to addresses)',
                    'reverse' => 'Reverse (addresses to names)',
                ]),
                TextInput::make('name')->label('Zone name')->placeholder('example.com')->required()->maxLength(253)
                    ->visible(fn (Get $get) => $get('kind') === 'forward'),
                TextInput::make('network')->placeholder('192.168.1.0/24')->required()->maxLength(253)
                    ->helperText('IPv4 with prefix length 8, 16 or 24, IPv6 with a multiple of 4, or the name of the zone (1.168.192.in-addr.arpa).')
                    ->visible(fn (Get $get) => $get('kind') === 'reverse'),
                Select::make('scope')->label('Replicate to')->required()->selectablePlaceholder(false)
                    ->options(fn () => self::dns()->scopeOptions()),
                self::updatesSelect(),
            ])
            ->action($this->run('Zone created', function (array $data, Dns $livewire) {
                $data['name'] ??= $data['network'];
                $livewire->openZone(self::dns()->createZone($data));
            }));
    }

    public function editZone(): Action
    {
        return $this->make('editZone', 'Zone properties', 'heroicon-o-cog-6-tooth', 'gray')
            ->visible(fn (Dns $livewire) => AdActions::canManage() && ($livewire->currentZone()['editable'] ?? false))
            ->modalWidth('2xl')
            ->modalDescription(fn (Dns $livewire) => $livewire->currentZone()['name'] ?? null)
            ->fillForm(fn (Dns $livewire) => $livewire->currentZone())
            ->schema([
                self::updatesSelect(),
                Toggle::make('aging')->label('Delete stale dynamic records (aging)')->live()
                    ->helperText('Scavenging has to be turned on at a DNS server too. Static records are never deleted.'),
                Grid::make(2)->visible(fn (Get $get) => (bool) $get('aging'))->schema([
                    TextInput::make('no_refresh')->label('No-refresh interval')->suffix('hours')->required()->integer()->minValue(0)->maxValue(8760),
                    TextInput::make('refresh')->label('Refresh interval')->suffix('hours')->required()->integer()->minValue(1)->maxValue(8760),
                ]),
            ])
            ->action($this->run('Zone updated', fn (array $data, Dns $livewire) => self::dns()->updateZone($livewire->zone, $data)));
    }

    public function deleteZone(): Action
    {
        return $this->make('deleteZone', 'Delete zone', 'heroicon-o-trash', 'danger')
            ->visible(fn (Dns $livewire) => AdActions::canManage() && ! ($livewire->currentZone()['critical'] ?? true))
            ->modalWidth('xl')
            ->modalDescription('The zone and all of its records are removed from Active Directory. This cannot be undone here.')
            ->modalSubmitActionLabel('Delete')
            ->schema(fn (Dns $livewire) => [
                TextInput::make('confirmation')->label('Type the name of the zone to confirm')->required()
                    ->placeholder($livewire->currentZone()['name'] ?? '')
                    ->rule(new In([$livewire->currentZone()['name'] ?? '']))
                    ->validationMessages(['in' => 'The name does not match.']),
            ])
            ->action($this->run('Zone deleted', function (array $data, Dns $livewire) {
                self::dns()->deleteZone($livewire->zone);
                $livewire->openZone('');
            }));
    }

    // --------------------------------------------------------------- Records
    // An open form has no $record any more when someone else changes the record, see existing().

    public function createRecord(): Action
    {
        return $this->make('createRecord', 'New record', 'heroicon-o-plus')
            ->visible(fn (Dns $livewire) => self::canEdit($livewire))
            ->modalWidth('2xl')
            ->fillForm(fn (Dns $livewire) => [
                'type' => $livewire->currentZone()['reverse'] ?? false ? 'PTR' : 'A',
                'ttl' => 3600, 'preference' => 10, 'priority' => 0, 'weight' => 100,
                'ptr' => false,
            ])
            ->schema([
                Select::make('type')->required()->live()->selectablePlaceholder(false)->options([
                    'A' => 'A – IPv4 address',
                    'AAAA' => 'AAAA – IPv6 address',
                    'CNAME' => 'CNAME – alias',
                    'MX' => 'MX – mail server',
                    'TXT' => 'TXT – text',
                    'SRV' => 'SRV – service',
                    'PTR' => 'PTR – pointer',
                    'NS' => 'NS – name server, or delegation of a subdomain',
                ]),
                ...self::recordFields(),
            ])
            ->action($this->run('Record created', fn (array $data, Dns $livewire) => self::dns()->createRecord($livewire->zone, $data)));
    }

    public function editRecord(): Action
    {
        return $this->make('editRecord', 'Edit', 'heroicon-o-pencil-square', 'gray')
            ->visible(fn (Dns $livewire, $record) => self::canEdit($livewire) && (! $record || $record['fields'] !== null))
            ->modalHeading(fn ($record) => $record ? "Edit {$record['type']} record" : 'Edit record')
            ->modalWidth('2xl')
            ->fillForm(fn ($record) => [
                ...$record['fields'],
                'type' => $record['type'],
                'name' => $record['name'],
                'ttl' => $record['ttl'],
                'dynamic' => $record['refreshed'] !== null,
                'ptr' => false,
            ])
            ->schema(fn ($record) => self::recordFields($record['type'] ?? ''))
            ->action($this->run('Record updated', fn (array $data, Dns $livewire, $record) => self::dns()
                ->updateRecord($livewire->zone, self::existing($record), $data)));
    }

    public function deleteRecord(): Action
    {
        return $this->make('deleteRecord', 'Delete', 'heroicon-o-trash', 'danger')
            ->visible(fn (Dns $livewire, $record) => self::canEdit($livewire) && ($record['type'] ?? null) !== 'SOA')
            ->requiresConfirmation()
            ->modalDescription(fn ($record) => $record ? "{$record['fqdn']} {$record['type']} {$record['data']}" : null)
            ->schema(fn ($record) => in_array($record['type'] ?? '', ['A', 'AAAA']) ? [self::deletePointer()] : [])
            ->action($this->run('Record deleted', fn (array $data, Dns $livewire, $record) => self::dns()
                ->deleteRecords($livewire->zone, [self::existing($record)], ! empty($data['ptr']))));
    }

    public function deleteRecords(): BulkAction
    {
        return BulkAction::make('deleteRecords')->label('Delete selected')
            ->icon('heroicon-o-trash')->modalIcon('heroicon-o-trash')->color('danger')
            ->visible(fn (Dns $livewire) => self::canEdit($livewire))
            ->requiresConfirmation()
            ->schema([self::deletePointer()])
            ->deselectRecordsAfterCompletion()
            ->action(fn ($action, Dns $livewire, array $data, Collection $records) => self::execute(
                $action, $livewire, 'Records deleted', $data, $records,
                fn () => self::dns()->deleteRecords($livewire->zone, $records, ! empty($data['ptr'])),
            ));
    }

    // --------------------------------------------------------------- Helpers

    private static function canEdit(Dns $livewire): bool
    {
        return AdActions::canManage() && ($livewire->currentZone()['editable'] ?? false);
    }

    private function make(string $name, string $label, string $icon, string $color = 'primary'): Action
    {
        return Action::make($name)->label($label)->icon($icon)->modalIcon($icon)->color($color)
            ->visible(fn () => AdActions::canManage());
    }

    private function run(string $success, Closure $operation): Closure
    {
        return fn ($action, Dns $livewire, array $data, $record = null) => self::execute(
            $action, $livewire, $success, $data, collect($record ? [$record] : []),
            fn () => $operation($data, $livewire, $record),
        );
    }

    /** Authorize, log, report the result and keep the form open if it failed. */
    private static function execute($action, Dns $livewire, string $success, array $data, Collection $records, Closure $operation): void
    {
        abort_unless(AdActions::canManage(), 403);
        $zone = $livewire->currentZone()['name'] ?? null;

        try {
            $operation();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title('Operation failed')->body(e(ActiveDirectory::explain($e)))
                ->danger()->persistent()->send();
            $action->halt();
        }

        Log::info("DNS: $success", [
            'by' => auth()->user()->name,
            'zone' => $zone,
            'records' => $records->map(fn (array $row) => "{$row['fqdn']} {$row['type']} {$row['data']}")->values()->all(),
            'data' => $data,
        ]);
        Notification::make()->title($success)->success()->send();
        $livewire->flushCachedTableRecords();
    }

    /** The record is looked up again when the form is submitted, and can be gone by then. */
    private static function existing(?array $record): array
    {
        return $record ?? throw new InvalidArgumentException('The record was changed in the meantime. Close the form and try again.');
    }

    private static function updatesSelect(): Select
    {
        return Select::make('updates')->label('Dynamic updates')->required()->selectablePlaceholder(false)
            ->options(DnsZones::UPDATES)
            ->helperText('With "Nonsecure and secure" anyone on the network can change records.');
    }

    private static function deletePointer(): Checkbox
    {
        return Checkbox::make('ptr')->label('Delete the PTR records of the addresses too');
    }

    /** Fields of a record. The type is the given one, or the one selected in the form. */
    private static function recordFields(?string $fixed = null): array
    {
        $for = fn (string ...$types) => fn (Get $get) => in_array($fixed ?? $get('type'), $types);
        $number = fn (string $name, string ...$types) => TextInput::make($name)->required()->integer()
            ->minValue(0)->maxValue(65535)->visible($for(...$types));
        $seconds = fn (string $name, string $label) => TextInput::make($name)->label($label)->suffix('seconds')
            ->required()->integer()->minValue(0)->maxValue(2147483647)->visible($for('SOA'));

        return [
            Grid::make(2)->schema([
                TextInput::make('name')->maxLength(253)->placeholder('@')
                    ->helperText(fn (Dns $livewire) => ($livewire->currentZone()['reverse'] ?? false)
                        ? 'The IP address, or the name inside the zone.'
                        : 'Empty or @ is the zone itself, * matches every other name.')
                    ->hidden($for('SOA'))->columnSpanFull(),

                TextInput::make('address')->required()->columnSpanFull()
                    ->label(fn (Get $get) => ($fixed ?? $get('type')) === 'AAAA' ? 'IPv6 address' : 'IPv4 address')
                    ->rule(fn (Get $get) => ($fixed ?? $get('type')) === 'AAAA' ? 'ipv6' : 'ipv4')
                    ->visible($for('A', 'AAAA')),
                $number('preference', 'MX')->helperText('The lowest value is tried first.'),
                $number('priority', 'SRV')->helperText('The lowest value is tried first.'),
                $number('weight', 'SRV')->helperText('Share among equal priorities.'),
                $number('port', 'SRV'),
                TextInput::make('target')->required()->maxLength(254)->columnSpanFull()->placeholder('server.example.com')
                    ->label(fn (Get $get) => match ($fixed ?? $get('type')) {
                        'MX' => 'Mail server',
                        'NS' => 'Name server',
                        'PTR' => 'Host name',
                        default => 'Target host',
                    })
                    ->helperText('The full name of the host.')
                    ->visible($for('CNAME', 'MX', 'NS', 'PTR', 'SRV')),
                Textarea::make('text')->required()->rows(4)->maxLength(16000)->columnSpanFull()
                    ->helperText('Each line is stored as a separate string. Strings longer than 255 characters are split automatically.')
                    ->visible($for('TXT')),

                TextInput::make('primary')->label('Primary server')->required()->maxLength(254)->visible($for('SOA')),
                TextInput::make('responsible')->label('Responsible person')->required()->maxLength(254)
                    ->helperText('An email address, stored with a dot in place of the @.')->visible($for('SOA')),
                TextInput::make('serial')->label('Serial number')->required()->integer()->minValue(0)->maxValue(4294967295)
                    ->helperText('Increases with every change, and cannot be decreased.')->visible($for('SOA')),
                $seconds('refresh', 'Refresh interval'),
                $seconds('retry', 'Retry interval'),
                $seconds('expire', 'Expires after'),
                $seconds('minimum', 'Minimum (negative answer) TTL'),

                TextInput::make('ttl')->label('TTL')->suffix('seconds')->required()->integer()->minValue(0)->maxValue(2147483647),
            ]),
            Checkbox::make('ptr')->label('Update the PTR record of the address too')
                ->helperText('Needs a reverse lookup zone for the address.')
                ->visible($for('A', 'AAAA')),
            Checkbox::make('dynamic')->label('Delete this record when it becomes stale')
                ->helperText('Only in zones with aging. Off: static record.')
                ->hidden($for('SOA')),
        ];
    }
}
