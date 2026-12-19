<?php

namespace App\Filament\Resources;

use App\Filament\Support\AdActions;
use App\Filament\Resources\AdOrganizationalUnitsResource\Pages;
use App\Models\AdOrganizationalUnits;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Infolists;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;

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
                        Tabs\Tab::make('Basic Details')
                        ->columns(3)
                        ->icon('heroicon-o-document-magnifying-glass')
                        ->schema([
                            Infolists\Components\TextEntry::make('name'),
                            Infolists\Components\TextEntry::make('distinguishedname'),
                            Infolists\Components\TextEntry::make('description'),
                            Infolists\Components\TextEntry::make('whencreated'),
                            Infolists\Components\TextEntry::make('whenchanged'),
                            Infolists\Components\TextEntry::make('showinadvancedviewonly'),
                            Infolists\Components\TextEntry::make('objectcategory'),
                            Infolists\Components\TextEntry::make('iscriticalsystemobject'),
                            Infolists\Components\TextEntry::make('gplink')
                        ]),
                    ])
                ])
            ]);
    }

    public static function table(Table $table): Table
    {
        $ad = new AdActions;

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                ->searchable()
                ->sortable()
                ->badge(),
                Tables\Columns\TextColumn::make('distinguishedname')
                ->searchable()
                ->sortable()
                ->copyable()
                ->copyMessage('Copied')
                ->copyMessageDuration(1500),
                Tables\Columns\TextColumn::make('description')
                ->searchable()
                ->sortable(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                $ad->createOu(),
            ])
            ->recordActions([
                ViewAction::make(),
                ActionGroup::make([
                    $ad->editDescription(),
                    $ad->rename(),
                    $ad->move(),
                    $ad->details(),
                    $ad->delete(),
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
            'index' => Pages\ListAdOrganizationalUnits::route('/'),
            //'create' => Pages\CreateAdOrgUnits::route('/create'),
            //'edit' => Pages\EditAdOrgUnits::route('/{record}/edit'),
            'view' => Pages\ViewAdOrganizationalUnits::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
