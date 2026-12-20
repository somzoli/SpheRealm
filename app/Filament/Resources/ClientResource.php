<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ClientResource\Pages;
use App\Filament\Resources\ClientResource\RelationManagers;
use App\Models\Client;
use App\Models\SshKeys;
use App\Services\ActiveDirectory;
use App\Services\RemoteAccess;
use Filament\Forms;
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
    protected static string | \UnitEnum | null $navigationGroup = 'Domain';
    protected static ?int $navigationSort = 3;
    protected static ?string $navigationLabel = 'Computers';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components(self::fields());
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
                ->options([
                    'linux' => 'Linux',
                    'windows' => 'Windows',
                    'macos' => 'MacOs',
                ]),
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

    private static function connectAction(): Action
    {
        return Action::make('connect')
            ->label(fn (Client $record) => 'Connect ('.strtoupper(RemoteAccess::protocol($record)).')')
            ->icon('heroicon-o-play')
            ->color('success')
            ->visible(fn (Client $record) => RemoteAccess::protocol($record) && auth()->user()->can('view', $record))
            ->modalHeading(fn (Client $record) => 'Log in to '.$record->name)
            ->modalWidth('md')
            ->modalSubmitActionLabel('Connect')
            // The login is only asked for when the computer answers.
            ->mountUsing(function (Schema $schema, Client $record, Action $action, RemoteAccess $remote) {
                $problem = null;
                $port = RemoteAccess::port($record);
                if (! $remote->isConfigured()) {
                    $problem = 'The gateway key is missing: generate one in Settings, Remote access.';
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
            ->action(function (Client $record, array $data, Action $action, RemoteAccess $remote) {
                abort_if(($data['method'] ?? null) === 'key' && ! self::canUseKeys(), 403);
                $ticket = $remote->issueTicket(auth()->user(), $record, $data);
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
                self::connectAction(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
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
            //'edit' => Pages\EditClient::route('/{record}/edit'),
        ];
    }
    public static function canCreate(): bool
    {
        return false;
    }
}
