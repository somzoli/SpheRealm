<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\EditAction;
use Filament\Actions\BulkActionGroup;
use App\Filament\Resources\SettingsResource\Pages\ListSettings;
use App\Filament\Resources\SettingsResource\Pages;
use App\Filament\Resources\SettingsResource\RelationManagers;
use App\Models\Settings;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\Layout\Stack;

class SettingsResource extends Resource
{
    protected static ?string $model = Settings::class;

    protected static string | \BackedEnum | null $navigationIcon = 'solar-settings-bold';
    protected static ?int $navigationSort = 0;
    protected static string | \UnitEnum | null $navigationGroup = 'Settings';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columnSpan('full')
                    ->description('Property')
                    ->columns(1)
                    ->schema([
                    TextInput::make('label')
                        ->label('Option')
                        ->readonly()
                        ->dehydrated(false),
                    TextInput::make('value')
                        ->label('Value')
                        ->hint('Data for this option'),
                ])->collapsible()->persistCollapsed(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Stack::make([
                    TextColumn::make('label')
                        ->label('Option')
                        ->sortable()
                        ->searchable()
                        ->badge()
                        ->description(fn ($record): string => $record->description),
                    TextColumn::make('value')
                        ->formatStateUsing(fn ($state) => $state === null ? 'Empty' : $state)
                        ->sortable()
                        ->searchable(),
                ]),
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
                 //   Tables\Actions\DeleteBulkAction::make(),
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
            'index' => ListSettings::route('/'),
            //'create' => Pages\CreateSettings::route('/create'),
            //'edit' => Pages\EditSettings::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
