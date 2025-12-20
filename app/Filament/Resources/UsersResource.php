<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Actions\Action;
use Throwable;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\BulkAction;
use App\Filament\Resources\UsersResource\Pages\ManageUsers;
use App\Filament\Resources\UsersResource\Pages;
use App\Filament\Resources\UsersResource\RelationManagers;
use App\Models\Users;
use App\Models\AdGroups;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use App\Models\User;
use Filament\Tables\Columns\TextColumn;
use Filament\Notifications\Notification;
use Spatie\Permission\Models\Role;
use App\Controller;

class UsersResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string | \BackedEnum | null $navigationIcon = 'solar-shield-user-bold';
    protected static ?int $navigationSort = 0;
    protected static string | \UnitEnum | null $navigationGroup = 'Access Shield';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                ->description('Edit')
                ->columns(3)
                ->schema([
                    TextInput::make('name')
                    ->readonly()
                    ->dehydrated(false),
                    Select::make('roles')
                    ->relationship('roles', 'name')
                    ->multiple()
                    ->preload()
                    ->searchable()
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
                ->label('Username'),
                TextColumn::make('realname')
                ->searchable()
                ->sortable()
                ->label('Name'),
                TextColumn::make('email')
                ->searchable()
                ->sortable(),
                TextColumn::make('domain')
                ->badge()
                ->searchable()
                ->sortable(),
                TextColumn::make('Roles.name')
                ->label('Roles')
                ->searchable(),
            ])
            ->headerActions([
                Action::make('Create')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->icon('heroicon-o-user-plus')
                ->modalIcon('heroicon-o-user-plus')
                ->schema([
                    Section::make()
                    ->columns(2)
                    ->columnSpan('full')
                    ->schema([
                        TextInput::make('name')
                        ->label('Username')
                        ->unique(ignoreRecord: true),
                        TextInput::make('realname')
                        ->unique(ignoreRecord: true),
                        TextInput::make('email')
                        ->maxLength(255)
                        ->email()
                        ->unique(ignoreRecord: true),
                        TextInput::make('password')
                        ->required()
                        ->maxLength(255)
                        ->password(),
                    ])
                ])
                ->action(function ($data, $model) {
                    $user = $model::create($data);
                    Notification::make()
                            ->title('Created')
                            ->icon('heroicon-m-check-circle')
                            ->success()
                            ->send();
                }),
                Action::make('import')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->label('Import Users')
                ->icon('heroicon-s-inbox-arrow-down')
                ->color('warning')
                ->action(function ($record) {
                    try {
                        // Run import in Helper
                        Controller::importUsers();
                        Notification::make()
                                ->title('Import done')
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
                }),
                Action::make('importgroup')
                ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                ->label('Import Users From Group')
                ->icon('heroicon-s-inbox-arrow-down')
                ->color('success')
                ->schema([
                    Select::make('name')
                        ->label('Group')
                        ->options(AdGroups::query()->pluck('name', 'distinguishedname'))
                        ->required(),
                ])
                ->action(function ($data) {
                    try {
                        // Run import from group
                        Controller::importUsersFromGroup($data);
                        Notification::make()
                                ->title('Import done')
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
                }),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                Action::make('Change Password')
                ->color('warning')
                ->icon('heroicon-m-lock-closed')
                ->modalIcon('heroicon-m-lock-closed')
                ->visible(fn ($record) => (empty($record->domain) && auth()->user()->hasRole('super_admin')))
                ->schema([
                    TextInput::make('password')
                    ->maxLength(255)
                    ->password()
                    ->required(),
                ])
                ->action(function (array $data, $record): void {
                    $record->update(['password' => $data['password']]);
                    Notification::make()
                            ->title('Password changed')
                            ->icon('heroicon-m-check-circle')
                            ->success()
                            ->send();
                }),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    BulkAction::make('assign')
                    ->visible(fn(): bool => auth()->user()->hasRole('super_admin'))
                    ->label('Assig Roles')
                    ->icon('heroicon-o-shield-exclamation')
                    ->modalIcon('heroicon-o-shield-exclamation')
                    ->color('warning')
                    ->form([
                        Select::make('role_name')
                            //->relationship('roles', 'name')
                            ->options(Role::query()->pluck('name', 'id'))
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->live()
                    ])
                    ->action(function ($data, $records): void {
                        foreach ($data['role_name'] as $id) {
                            $rolename[] = Role::where('id', $id)->first()->name;
                        }
                        foreach ($records as $record) {
                            $record->syncRoles($rolename);
                        }
                        Notification::make()
                        ->title('Saved successfully')
                        ->success()
                        ->send();
                    }),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageUsers::route('/'),
        ];
    }
    public static function canCreate(): bool
    {
        return false;
    }
}
