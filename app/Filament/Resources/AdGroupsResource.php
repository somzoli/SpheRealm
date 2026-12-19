<?php

namespace App\Filament\Resources;

use App\Filament\Support\AdActions;
use App\Filament\Resources\AdGroupsResource\Pages;
use App\Models\AdGroups;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
//use Illuminate\Database\Eloquent\Builder;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Infolists;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;

class AdGroupsResource extends Resource
{
    protected static ?string $model = AdGroups::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-user-group';
    protected static string | \UnitEnum | null $navigationGroup = 'Domain';
    protected static ?int $navigationSort = 1;
    protected static ?string $navigationLabel = 'Groups';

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
                            Infolists\Components\TextEntry::make('samaccountname'),
                            Infolists\Components\TextEntry::make('mail'),
                            Infolists\Components\TextEntry::make('proxyaddresses'),
                            Infolists\Components\TextEntry::make('whencreated'),
                            Infolists\Components\TextEntry::make('whenchanged'),
                            Infolists\Components\TextEntry::make('iscriticalsystemobject'),
                            Infolists\Components\TextEntry::make('distinguishedname'),
                            Infolists\Components\TextEntry::make('objectcategory'),
                            Infolists\Components\TextEntry::make('objectclass')
                            ->html(),
                            Infolists\Components\TextEntry::make('gidnumber'),
                        ]),
                        Tabs\Tab::make('Members')
                        ->icon('heroicon-o-user-group')
                        ->schema([
                            Infolists\Components\TextEntry::make('member')
                                ->columnSpanFull()
                                ->listWithLineBreaks()
                                ->html(), 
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
                Tables\Columns\TextColumn::make('mail')
                ->searchable()
                ->sortable()
                ->icon('heroicon-m-envelope')
                ->copyable()
                ->copyMessage('Copied')
                ->copyMessageDuration(1500),
                Tables\Columns\TextColumn::make('proxyaddresses')
                ->searchable()
                ->sortable()
                ->wrap()
                ->icon('heroicon-m-envelope')
                ->copyable()
                ->copyMessage('Copied')
                ->copyMessageDuration(1500),
                Tables\Columns\TextColumn::make('description')
                ->searchable()
                ->sortable()
                ->wrap(),
                Tables\Columns\TextColumn::make('distinguishedname')
                ->searchable()
                ->sortable()
                ->wrap()
                ->copyable()
                ->copyMessage('Copied')
                ->copyMessageDuration(1500)
            ])
            ->filters([
                //
            ])
            ->headerActions([
                $ad->createGroup(),
            ])
            ->recordActions([
                ViewAction::make(),
                ActionGroup::make([
                    $ad->editGroup(),
                    $ad->members(),
                    $ad->groups(),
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
            'index' => Pages\ListAdGroups::route('/'),
            //'create' => Pages\CreateAdGroups::route('/create'),
            //'edit' => Pages\EditAdGroups::route('/{record}/edit'),
            'view' => Pages\ViewAdGroups::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
