<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\EditAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\SshKeysResource\Pages\ListSshKeys;
use App\Filament\Resources\SshKeysResource\Pages;
use App\Filament\Resources\SshKeysResource\RelationManagers;
use App\Models\SshKeys;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Infolists\Components\Section;

class SshKeysResource extends Resource
{
    protected static ?string $model = SshKeys::class;

    protected static string | \BackedEnum | null $navigationIcon = 'solar-key-bold';
    protected static ?int $navigationSort = 0;
    protected static string | \UnitEnum | null $navigationGroup = 'Settings';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                \Filament\Schemas\Components\Section::make()
                ->description('Properties')
                ->columnSpan('full')
                ->columns(1)
                ->schema([
                    TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                    TextInput::make('username')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                    TextInput::make('description')
                    ->maxLength(255),
                ]),
                \Filament\Schemas\Components\Section::make()
                ->description('Key Data')
                ->columns(2)
                ->columnSpan('full')
                ->schema([
                    Textarea::make('private')
                    ->label('Private KEY content')
                    ->required()
                    ->maxLength(5000)
                    ->rows(10)
                    ->cols(20)
                    ->unique(ignoreRecord: true),
                    Textarea::make('public')
                    ->label('Public KEY content')
                    ->maxLength(5000)
                    ->rows(10)
                    ->cols(20)
                    ->unique(ignoreRecord: true),
                ])
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                ->searchable()
                ->sortable(),
                TextColumn::make('username')
                ->searchable()
                ->sortable()
                ->copyable()
                ->copyMessage('Data copied')
                ->copyMessageDuration(1500),
                TextColumn::make('description')
                ->searchable()
                ->sortable(),
                TextColumn::make('private')
                ->searchable()
                ->sortable()
                ->wrap()
                ->limit(30)
                ->copyable()
                ->copyMessage('Data copied')
                ->copyMessageDuration(1500),
                TextColumn::make('public')
                ->searchable()
                ->sortable()
                ->wrap()
                ->limit(30)
                ->copyable()
                ->copyMessage('Data copied')
                ->copyMessageDuration(1500),
            ])
            ->contentGrid([
                'md' => 2,
                'xl' => 3,
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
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
            'index' => ListSshKeys::route('/'),
            //'create' => Pages\CreateSshKeys::route('/create'),
            //'edit' => Pages\EditSshKeys::route('/{record}/edit'),
        ];
    }
}
