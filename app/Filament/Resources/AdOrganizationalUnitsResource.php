<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Throwable;
use Filament\Actions\ViewAction;
use App\Filament\Resources\AdOrganizationalUnitsResource\Pages\ListAdOrganizationalUnits;
use App\Filament\Resources\AdOrganizationalUnitsResource\Pages\ViewAdOrganizationalUnits;
use App\Filament\Resources\AdOrganizationalUnitsResource\Pages;
use App\Filament\Resources\AdOrganizationalUnitsResource\RelationManagers;
use App\Models\AdOrganizationalUnits;
use App\Models\AdGroups;
use App\Models\AdUsers;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Infolists;
use Filament\Forms\Components\Split;
use Filament\Notifications\Notification;

class AdOrganizationalUnitsResource extends Resource
{
    protected static ?string $model = AdOrganizationalUnits::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-c-building-library';
    protected static string | \UnitEnum | null $navigationGroup = 'Domain';
    protected static ?int $navigationSort = 2;
    protected static ?string $navigationLabel = 'Org Units';

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('User data')
                ->columnSpan('full')
                ->schema([
                    Tabs::make('Tabs')
                    ->tabs([
                        Tab::make('Basic Details')
                        ->columns(3)
                        ->icon('heroicon-o-document-magnifying-glass')
                        ->schema([
                            TextEntry::make('name'),
                            TextEntry::make('distinguishedname'),
                            TextEntry::make('description'),
                            TextEntry::make('whencreated'),
                            TextEntry::make('whenchanged'),
                            TextEntry::make('showinadvancedviewonly'),
                            TextEntry::make('objectcategory'),
                            TextEntry::make('iscriticalsystemobject'),
                            TextEntry::make('gplink')
                        ]),
                    ])
                ])
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                ->searchable()
                ->sortable()
                ->badge(),
                TextColumn::make('distinguishedname')
                ->searchable()
                ->sortable()
                ->copyable()
                ->copyMessage('Copied')
                ->copyMessageDuration(1500),
                TextColumn::make('description')
                ->searchable()
                ->sortable(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Action::make('Create OrganizationalUnit')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->icon('heroicon-o-plus')
                ->modalIcon('heroicon-o-plus')
                ->schema([
                    Section::make([
                        TextInput::make('name')
                        ->maxLength(50)
                        ->required(),
                        TextInput::make('description')
                        ->maxLength(255),
                    ])->columns(2),
                    Section::make([
                        Select::make('organizational_unit')
                        ->options(AdOrganizationalUnits::allOus())
                        ->preload()
                        ->searchable()
                    ])->columns(1),
                ])->action(function ($data) {
                    try {
                        AdOrganizationalUnits::createOu($data);
                        Notification::make()
                            ->title('Created')
                            ->icon('heroicon-m-check-circle')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('Create Process Failed')
                            ->icon('heroicon-o-exclamation-triangle')
                            ->body($e->getMessage())
                            ->persistent()
                            ->danger()
                            ->send();
                    }
                    
                }),
            ])
            ->recordActions([
                //Tables\Actions\EditAction::make(),
                ViewAction::make(),
            ])
            ->toolbarActions([
                /*Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),*/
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
            'index' => ListAdOrganizationalUnits::route('/'),
            //'create' => Pages\CreateAdOrgUnits::route('/create'),
            //'edit' => Pages\EditAdOrgUnits::route('/{record}/edit'),
            'view' => ViewAdOrganizationalUnits::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
