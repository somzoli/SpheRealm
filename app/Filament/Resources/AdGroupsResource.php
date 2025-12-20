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
use App\Filament\Resources\AdGroupsResource\Pages\ListAdGroups;
use App\Filament\Resources\AdGroupsResource\Pages\ViewAdGroups;
use App\Filament\Resources\AdGroupsResource\Pages;
use App\Filament\Resources\AdGroupsResource\RelationManagers;
use App\Models\AdGroups;
use App\Models\AdUsers;
use App\Models\AdOrganizationalUnits;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
//use Illuminate\Database\Eloquent\Builder;
use LdapRecord\Query\Model\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Infolists;
use Filament\Forms\Components\Split;
use Filament\Notifications\Notification;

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
                        Tab::make('Basic Details')
                        ->columns(3)
                        ->icon('heroicon-o-document-magnifying-glass')
                        ->schema([
                            TextEntry::make('name'),
                            TextEntry::make('samaccountname'),
                            TextEntry::make('mail'),
                            TextEntry::make('proxyaddresses'),
                            TextEntry::make('whencreated'),
                            TextEntry::make('whenchanged'),
                            TextEntry::make('iscriticalsystemobject'),
                            TextEntry::make('distinguishedname'),
                            TextEntry::make('objectcategory'),
                            TextEntry::make('objectclass')
                            ->html(),
                            TextEntry::make('gidnumber'),
                        ]),
                        Tab::make('Members')
                        ->icon('heroicon-o-user-group')
                        ->schema([
                            TextEntry::make('member')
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
        return $table
            ->columns([
                TextColumn::make('name')
                ->searchable()
                ->sortable()
                ->badge(),
                TextColumn::make('mail')
                ->searchable()
                ->sortable()
                ->icon('heroicon-m-envelope')
                ->copyable()
                ->copyMessage('Copied')
                ->copyMessageDuration(1500),
                TextColumn::make('proxyaddresses')
                ->searchable()
                ->sortable()
                ->wrap()
                ->icon('heroicon-m-envelope')
                ->copyable()
                ->copyMessage('Copied')
                ->copyMessageDuration(1500),
                TextColumn::make('description')
                ->searchable()
                ->sortable()
                ->wrap(),
                TextColumn::make('distinguishedname')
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
                Action::make('Create Group')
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
                        TextInput::make('email')
                        ->maxLength(255),
                    ])->columns(2),
                    Section::make([
                        Select::make('users')
                        ->options(AdUsers::allUsers())
                        ->multiple()
                        ->preload()
                        ->searchable(),
                        Select::make('organizational_unit')
                        ->options(AdOrganizationalUnits::allOus())
                        ->preload()
                        ->searchable()
                    ])->columns(2),
                ])->action(function ($data) {
                    try {
                        AdGroups::createGroup($data);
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
            'index' => ListAdGroups::route('/'),
            //'create' => Pages\CreateAdGroups::route('/create'),
            //'edit' => Pages\EditAdGroups::route('/{record}/edit'),
            'view' => ViewAdGroups::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
