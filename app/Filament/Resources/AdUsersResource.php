<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\Action;
use Throwable;
use Filament\Actions\ViewAction;
use App\Filament\Resources\AdUsersResource\Pages\ListAdUsers;
use App\Filament\Resources\AdUsersResource\Pages\ViewAdUser;
use App\Filament\Resources\AdUsersResource\Pages;
use App\Filament\Resources\AdUsersResource\RelationManagers;
use App\Models\AdUsers;
use App\Models\AdGroups;
use App\Models\AdOrganizationalUnits;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use LdapRecord\Models\ActiveDirectory\User;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Filters;
use Filament\Infolists;
use Filament\Notifications\Notification;
use Filament\Forms\Components\Split;

class AdUsersResource extends Resource
{
    protected static ?string $model = AdUsers::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-user';
    protected static string | \UnitEnum | null $navigationGroup = 'Domain';
    protected static ?int $navigationSort = 0;
    protected static ?string $navigationLabel = 'Accounts';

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
                            ImageEntry::make('jpegphoto')
                                ->label('Photo')
                                ->height(100)
                                ->circular()
                                ->checkFileExistence(false)
                                ->disk('public')
                                ->columnSpanFull()
                                ->visible(fn($record):bool => !empty($record->jpegphoto)),
                            TextEntry::make('samaccountname'),
                            TextEntry::make('mail'),
                            TextEntry::make('displayname'),
                            TextEntry::make('otherMailbox'),
                            TextEntry::make('lastlogon'),
                            TextEntry::make('accountexpires'),
                            TextEntry::make('userprincipalname'),
                            TextEntry::make('distinguishedname'),
                            TextEntry::make('uidnumber'),
                            TextEntry::make('whenchanged'),
                            TextEntry::make('badpwdcount'),
                            TextEntry::make('loginshell'),
                            TextEntry::make('active')
                            ->badge(),
                        ]),
                        Tab::make('Membership')
                        ->icon('heroicon-o-user-group')
                        ->schema([
                            TextEntry::make('memberof')
                                ->columnSpanFull()
                                ->listWithLineBreaks()
                                ->html(), 
                        ]),
                    ])
                ])
            ]);
    }

    public static function  form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make([
                    TextInput::make('samaccountname')
                    ->label('Username')
                    ->maxLength(50),
                    TextInput::make('name')
                    ->maxLength(50),
                    TextInput::make('mail')
                    ->label('Email')
                    ->maxLength(255)
                    ->email(),
                    TextInput::make('description')
                    ->maxLength(255),
                    TextInput::make('password')
                        ->required()
                        ->maxLength(255)
                        ->password(),
                ])->columns(2),
                Section::make([
                    Select::make('groups')
                    ->options(AdGroups::allGroups())
                    ->multiple()
                    ->preload()
                    ->searchable(),
                    Select::make('organizational_unit')
                    ->options(AdOrganizationalUnits::allOus())
                    ->preload()
                    ->searchable()
                ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordClasses(fn ($record) => match ($record->active) {
                'False' => 'opacity-60 border-l-2 !border-l-orange-600 !dark:border-l-orange-300',
                'True' => 'border-l-2 !border-l-green-600 !dark:border-l-green-300',
                default => null,
            })
            ->columns([
                ImageColumn::make('jpegphoto')
                ->label('Photo')
                ->circular(),
                TextColumn::make('samaccountname')
                ->searchable()
                ->sortable()
                ->badge(),
                TextColumn::make('active')
                ->searchable()
                ->sortable(),
                TextColumn::make('name')
                ->searchable()
                ->sortable(),
                TextColumn::make('mail')
                ->searchable()
                ->sortable()
                ->icon('heroicon-m-envelope')
                ->copyable()
                ->copyMessage('Copied')
                ->copyMessageDuration(1500),
                TextColumn::make('otherMailbox')
                ->searchable()
                ->sortable()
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
                SelectFilter::make('active')
                ->options([
                    'True' => 'Active',
                    'False' => 'Disabled',
                ])->attribute('active')
                ->label('Active Status'),
            ])
            ->headerActions([
                Action::make('Create')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->icon('heroicon-o-user-plus')
                ->modalIcon('heroicon-o-user-plus')
                ->schema([
                    Section::make([
                        TextInput::make('username')
                        ->maxLength(50)
                        ->required(),
                        TextInput::make('name')
                        ->maxLength(50)
                        ->required(),
                        TextInput::make('email')
                        ->maxLength(255)
                        ->email()
                        ->required(),
                        TextInput::make('description')
                        ->maxLength(255),
                        TextInput::make('password')
                        ->required()
                        ->maxLength(255)
                        ->password(),
                    ])->columns(2),
                    Section::make([
                        Select::make('groups')
                        ->options(AdGroups::allGroups())
                        ->multiple()
                        ->required()
                        ->preload()
                        ->searchable(),
                        Select::make('organizational_unit')
                        ->options(AdOrganizationalUnits::allOus())
                        ->required()
                        ->preload()
                        ->searchable()
                    ])->columns(2),
                ])->action(function ($data) {
                    try {
                        AdUsers::createUser($data);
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
                /*Tables\Actions\EditAction::make()
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->icon('heroicon-o-pencil')
                ->modalIcon('heroicon-o-pencil-square'),*/ 
                ViewAction::make(),
                Action::make('ResetPasswd')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->icon('heroicon-o-key')
                ->modalIcon('heroicon-o-key')
                ->color('warning')
                ->schema([
                    Section::make([
                        TextInput::make('password')
                        ->required()
                        ->maxLength(255)
                        ->password(),
                    ])->columns(1),
                ])->action(function (AdUsers $admodel,$data) {
                    try {
                        AdUsers::resetPassword($admodel,$data);
                        Notification::make()
                            ->title('Password Updated')
                            ->icon('heroicon-m-check-circle')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('Process Failed')
                            ->icon('heroicon-o-exclamation-triangle')
                            ->body($e->getMessage())
                            ->persistent()
                            ->danger()
                            ->send();
                    }
                    
                }),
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
            'index' => ListAdUsers::route('/'),
            //'create' => Pages\CreateAdUsers::route('/create'),
            //'edit' => Pages\EditAdUsers::route('/{record}/edit'),
            'view' => ViewAdUser::route('/{record}'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
