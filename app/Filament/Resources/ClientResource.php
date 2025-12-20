<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\Action;
use Throwable;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Filament\Resources\ClientResource\Pages\CreateClient;
use App\Filament\Resources\ClientResource\Pages;
use App\Filament\Resources\ClientResource\RelationManagers;
use App\Models\Client;
use Filament\Forms;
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
            ->components([
                TextInput::make('name')
                    ->unique(ignoreRecord: true)
                    ->required()
                    ->label('Client Name'),
                    TextInput::make('ip')
                    ->unique(ignoreRecord: true)
                    ->required()
                    ->ipv4()
                    ->label('IP address'),
                    Select::make('type')
                    ->required()
                    ->label('Type')
                    ->options([
                        'linux' => 'Linux',
                        'windows' => 'Windows',
                        'macos' => 'MacOs',
                    ]),
                    TextInput::make('description')
                    ->label('Description'),
                    /*Forms\Components\TextInput::make('port')
                    ->required()
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(65535)
                    ->label('Port'),*/
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                ->searchable()
                ->sortable(),
                TextColumn::make('ip')
                ->searchable()
                ->sortable(),
                TextColumn::make('type')
                ->label('Type')
                ->searchable()
                ->sortable(),
                TextColumn::make('description')
                ->searchable()
                ->sortable(),
                /*Tables\Columns\TextColumn::make('port')
                ->searchable()
                ->sortable(),*/
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Action::make('Create')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->icon('heroicon-o-user-plus')
                ->modalIcon('heroicon-o-user-plus')
                ->schema([
                    TextInput::make('name')
                    ->unique(ignoreRecord: true)
                    ->required()
                    ->label('Client Name'),
                    TextInput::make('ip')
                    ->unique(ignoreRecord: true)
                    ->required()
                    ->ipv4()
                    ->label('IP address'),
                    Select::make('type')
                    ->required()
                    ->label('Type')
                    ->options([
                        'linux' => 'Linux',
                        'windows' => 'Windows',
                        'macos' => 'MacOs',
                    ]),
                    TextInput::make('description')
                    ->label('Description'),
                    /*Forms\Components\TextInput::make('port')
                    ->required()
                    ->numeric()
                    ->minValue(1)
                    ->maxValue(65535)
                    ->label('Port'),*/
                ])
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
                        Controller::importServers();
                        Notification::make()
                                ->title('Client Import Done')
                                ->icon('heroicon-m-check-circle')
                                ->persistent()
                                ->success()
                                ->send();
                    } catch (Throwable $e) {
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
            'index' => ListClients::route('/'),
            'create' => CreateClient::route('/create'),
            //'edit' => Pages\EditClient::route('/{record}/edit'),
        ];
    }
    public static function canCreate(): bool
    {
        return false;
    }
}
