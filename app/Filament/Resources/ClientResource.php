<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ClientResource\Pages;
use App\Filament\Resources\ClientResource\RelationManagers;
use App\Models\Client;
use App\Models\SshKeys;
use App\Services\ActiveDirectory;
use App\Services\Agents;
use App\Services\RemoteAccess;
use Filament\Forms;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Notifications\Notification;
use App\Controller;

class ClientResource extends Resource
{
    protected static ?string $model = Client::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-s-computer-desktop';
    protected static string | \UnitEnum | null $navigationGroup = 'Device Management';
    protected static ?int $navigationSort = 1;
    protected static ?string $modelLabel = 'device';

    private const TYPES = [
        'linux' => 'Linux',
        'windows' => 'Windows',
        'macos' => 'MacOs',
        'android' => 'Android',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components(self::fields());
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Device')
                    ->columnSpanFull()
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('hostname')->label('Host name')->placeholder('None'),
                        TextEntry::make('ip')->label('IP address')->placeholder('None'),
                        TextEntry::make('type')->formatStateUsing(fn (string $state) => self::TYPES[$state] ?? $state),
                        TextEntry::make('port')
                            ->state(fn (Client $record) => $record->port ?? (RemoteAccess::protocol($record) ? RemoteAccess::port($record).' (default)' : null))
                            ->placeholder('None'),
                        TextEntry::make('description')->placeholder('None'),
                    ]),
                Section::make('Agent')
                    ->columnSpanFull()
                    ->columns(3)
                    ->schema([
                        TextEntry::make('agent.id')
                            ->label('State')
                            ->badge()
                            ->placeholder('No agent is installed')
                            ->formatStateUsing(fn (Client $record) => self::agentState($record))
                            ->color(fn (Client $record) => self::agentColor($record)),
                        TextEntry::make('agent.os')->label('System')->placeholder('Unknown')->visible(fn (Client $record) => (bool) $record->agent),
                        TextEntry::make('agent.version')->label('Version')->placeholder('Unknown')->visible(fn (Client $record) => (bool) $record->agent),
                        TextEntry::make('agent.seen_at')->label('Last seen')->since()->dateTimeTooltip()->placeholder('Never')->visible(fn (Client $record) => (bool) $record->agent),
                        TextEntry::make('agent.problem')->label('Problem')->color('danger')->visible(fn (Client $record) => filled($record->agent?->problem)),
                    ]),
            ]);
    }

    private static function agentState(Client $record): string
    {
        return app(Agents::class)->isOnline($record->agent) ? 'Connected' : 'Offline';
    }

    private static function agentColor(Client $record): string
    {
        return app(Agents::class)->isOnline($record->agent) ? 'success' : 'gray';
    }

    private static function fields(): array
    {
        return [
            Forms\Components\TextInput::make('name')
                ->unique(ignoreRecord: true)
                ->required()
                ->label('Client Name'),
            Forms\Components\TextInput::make('hostname')
                ->maxLength(255)
                ->regex('/^[A-Za-z0-9._-]+$/')
                ->requiredWithout('ip')
                ->label('Host name')
                ->helperText('Looked up at every connection, before the IP address.'),
            Forms\Components\TextInput::make('ip')
                ->ipv4()
                ->requiredWithout('hostname')
                ->label('IP address'),
            Forms\Components\Select::make('type')
                ->required()
                ->label('Type')
                ->options(self::TYPES),
            Forms\Components\TextInput::make('port')
                ->integer()
                ->minValue(1)
                ->maxValue(65535)
                ->label('Port')
                ->helperText('Empty: 22 for Linux, 3389 for Windows, 5900 for MacOs.'),
            Forms\Components\TextInput::make('description')
                ->label('Description'),
        ];
    }

    /** Whether the agent of the computer is connected, and this user may use it. */
    public static function hasAgent(Client $record): bool
    {
        return auth()->user()->can('manageAgent', $record) && app(Agents::class)->isOnline($record->agent);
    }

    private static function hasAgentData(Client $record): bool
    {
        return $record->agent && auth()->user()->can('manageAgent', $record);
    }

    /** The page of the device, with the direct connection for the time when its agent is not connected. */
    public static function deviceAction(): Action
    {
        return Action::make('device')
            ->label('Device')
            ->icon('heroicon-o-computer-desktop')
            ->color('gray')
            ->visible(fn (Client $record) => self::canView($record))
            ->url(fn (Client $record) => self::getUrl('view', ['record' => $record]));
    }

    /** What the agent tells, or what it told last while it is not connected. */
    public static function agentDataAction(): Action
    {
        return Action::make('agentData')
            ->label('Agent data')
            ->icon('heroicon-o-cpu-chip')
            ->color('primary')
            ->visible(fn (Client $record) => self::hasAgentData($record))
            ->url(fn (Client $record) => self::getUrl('agent', ['record' => $record]));
    }

    public static function editAction(): EditAction
    {
        return EditAction::make()->schema(self::fields());
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            // The agent is deleted with the computer, so its connection has to end too.
            ->before(fn (Client $record, Agents $agents) => $record->agent && $agents->remove($record->agent));
    }

    /** The screen of the computer through its agent. SSH, RDP and VNC stay for computers without one. */
    public static function remoteControlAction(): Action
    {
        return Action::make('remoteControl')
            ->label('Remote control')
            ->icon('heroicon-o-computer-desktop')
            ->color('success')
            ->visible(fn (Client $record) => self::hasAgent($record) && ! $record->agent->isMobile())
            ->url(fn (Client $record) => self::getUrl('agent', ['record' => $record]).'#screen'); // a tab of the page
    }

    /** SSH, RDP or VNC: directly, or through the agent, which needs no open port on the computer. */
    public static function connectAction(bool $throughAgent = false): Action
    {
        return Action::make('connect')
            ->label(fn (Client $record) => ($throughAgent ? ($record->type === 'linux' ? 'Terminal' : 'Desktop') : 'Connect').' ('.strtoupper(RemoteAccess::protocol($record)).')')
            ->icon($throughAgent ? 'heroicon-o-computer-desktop' : 'heroicon-o-play')
            ->color($throughAgent ? 'primary' : 'success')
            ->visible(fn (Client $record) => RemoteAccess::protocol($record) && auth()->user()->can('view', $record)
                && self::hasAgent($record) === $throughAgent)
            ->modalHeading(fn (Client $record) => 'Log in to '.$record->name)
            ->modalWidth('md')
            ->modalSubmitActionLabel('Connect')
            // The login is only asked for when the computer answers.
            ->mountUsing(function (Schema $schema, Client $record, Action $action, RemoteAccess $remote) use ($throughAgent) {
                $problem = null;
                $port = RemoteAccess::port($record);
                if (! $remote->isConfigured()) {
                    $problem = 'The gateway key is missing: generate one in Settings, Remote access.';
                } elseif ($throughAgent) {
                    // The agent tells if nothing answers on the port.
                } elseif (! $address = $remote->address($record)) {
                    $problem = "The address of $record->hostname could not be found.";
                } elseif (! $remote->isReachable($address, $port)) {
                    $problem = "$address does not answer on port $port.";
                }
                if ($problem) {
                    Notification::make()
                        ->title($record->name.' is not available')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->body(e($problem))
                        ->danger()
                        ->send();
                    $action->cancel();
                }
                $schema->fill(['method' => 'password', 'domain' => ActiveDirectory::domainName()]);
            })
            ->schema(fn (Client $record) => [
                Forms\Components\Radio::make('method')
                    ->label('Log in with')
                    ->options(['password' => 'Password', 'key' => 'SSH key'])
                    ->inline()
                    ->inlineLabel(false)
                    ->required()
                    ->live()
                    ->visible($record->type === 'linux' && self::canUseKeys()),
                Forms\Components\Select::make('ssh_key')
                    ->label('SSH key')
                    ->options(fn () => SshKeys::orderBy('name')->get()->mapWithKeys(fn ($key) => [$key->id => "$key->name ($key->username)"]))
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn ($state, Set $set) => $set('username', SshKeys::find($state)?->username))
                    ->visible(fn (Get $get) => $get('method') === 'key'),
                Forms\Components\TextInput::make('username')
                    ->required($record->type !== 'macos')
                    ->helperText($record->type === 'macos' ? 'Leave empty if the computer only asks for a VNC password.' : null)
                    ->autocomplete('off'),
                Forms\Components\TextInput::make('password')
                    ->password()
                    ->revealable()
                    ->required()
                    ->autocomplete('off')
                    ->visible(fn (Get $get) => $get('method') !== 'key'),
                Forms\Components\TextInput::make('passphrase')
                    ->label('Passphrase of the key')
                    ->password()
                    ->revealable()
                    ->autocomplete('off')
                    ->visible(fn (Get $get) => $get('method') === 'key'),
                Forms\Components\TextInput::make('domain')
                    ->helperText('Empty for a local account.')
                    ->visible($record->type === 'windows'),
            ])
            ->action(function (Client $record, array $data, Action $action, RemoteAccess $remote) use ($throughAgent) {
                abort_if(($data['method'] ?? null) === 'key' && ! self::canUseKeys(), 403);
                $ticket = $remote->issueTicket(auth()->user(), $record, $data, $throughAgent);
                // The console is a page of its own, outside the SPA navigation of the panel.
                $action->redirect(route('filament.admin.console', $ticket), navigate: false);
            });
    }

    private static function canUseKeys(): bool
    {
        return auth()->user()->can('viewAny', SshKeys::class);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('agent'))
            // Without an agent, or the permission for it, the page of the device is left.
            ->recordAction(null)
            ->recordUrl(fn (Client $record) => match (true) {
                self::hasAgentData($record) => self::getUrl('agent', ['record' => $record]),
                self::canView($record) => self::getUrl('view', ['record' => $record]),
                default => null,
            })
            ->columns([
                Tables\Columns\TextColumn::make('name')
                ->searchable()
                ->sortable(),
                Tables\Columns\TextColumn::make('hostname')
                ->label('Host name')
                ->searchable()
                ->sortable(),
                Tables\Columns\TextColumn::make('ip')
                ->searchable()
                ->sortable(),
                Tables\Columns\TextColumn::make('type')
                ->label('Type')
                ->searchable()
                ->sortable(),
                Tables\Columns\TextColumn::make('agent.id')
                ->label('Agent')
                ->badge()
                ->placeholder('None')
                ->formatStateUsing(fn (Client $record) => self::agentState($record))
                ->color(fn (Client $record) => self::agentColor($record))
                ->tooltip(fn (Client $record) => $record->agent?->problem ?? ($record->agent?->seen_at ? 'Last seen '.$record->agent->seen_at->diffForHumans() : null)),
                Tables\Columns\TextColumn::make('description')
                ->searchable()
                ->sortable()
                ->wrap(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Action::make('Create')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->icon('heroicon-o-user-plus')
                ->modalIcon('heroicon-o-user-plus')
                ->schema(self::fields())
                ->action(function ($data, $model) {
                    $client = $model::create($data);
                    Notification::make()
                            ->title('Created')
                            ->icon('heroicon-m-check-circle')
                            ->success()
                            ->send();
                }),
                Action::make('import')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->label('Import Clients')
                ->action(function ($record) {
                    try {
                        // Run import in Helper
                        $result = Controller::importServers();
                        Notification::make()
                                ->title('Client Import Done')
                                ->body(e($result['imported'].' computers'.($result['unresolved']
                                    ? ', no address found for: '.implode(', ', $result['unresolved'])
                                    : '')))
                                ->icon('heroicon-m-check-circle')
                                ->persistent()
                                ->success()
                                ->send();
                    } catch (\Throwable $e) {
                        // Show error message to user
                        Notification::make()
                                ->title('Connection error')
                                ->icon('heroicon-o-exclamation-triangle')
                                ->body($e->getMessage())
                                ->persistent()
                                ->danger()
                                ->send();
                    }
                })
                ->icon('heroicon-s-inbox-arrow-down')
                ->color('warning'),
            ])
            ->recordActions([
                self::agentDataAction(),
                self::editAction(),
                self::deleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->before(fn ($records, Agents $agents) => $records->each(fn (Client $record) => $record->agent && $agents->remove($record->agent))),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClients::route('/'),
            'create' => Pages\CreateClient::route('/create'),
            'view' => Pages\ViewClient::route('/{record}'),
            'agent' => Pages\ManageAgent::route('/{record}/agent'),
            //'edit' => Pages\EditClient::route('/{record}/edit'),
        ];
    }
    public static function canCreate(): bool
    {
        return false;
    }
}
