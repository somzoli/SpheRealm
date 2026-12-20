<?php

namespace App\Filament\Support;

use App\Services\ActiveDirectory;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\In;
use LdapRecord\Models\ActiveDirectory\Entry;
use Throwable;

/**
 * Active Directory operations as Filament actions.
 *
 * The tables and the AD Browser offer the same operations. The object is the table
 * record, or the `guid` action argument.
 */
class AdActions
{
    public static function canManage(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    private static function ad(): ActiveDirectory
    {
        return app(ActiveDirectory::class);
    }

    // ----------------------------------------------- Operations of a listed object

    /** @return array<Action> */
    public function forUser(): array
    {
        return [
            $this->editUser(),
            $this->resetPassword(),
            $this->photo(),
            $this->unlock()->visible(fn ($record) => self::canManage() && $record->locked === 'True'),
            $this->enable()->visible(fn ($record) => self::canManage() && $record->active === 'False'),
            $this->disable()->visible(fn ($record) => self::canManage() && $record->active === 'True'),
            $this->groups(),
            $this->rename(),
            $this->move(),
            $this->details(),
            $this->delete(),
        ];
    }

    /** @return array<Action> */
    public function forGroup(): array
    {
        return [
            $this->editGroup(),
            $this->members(),
            $this->groups(),
            $this->rename(),
            $this->move(),
            $this->details(),
            $this->delete(),
        ];
    }

    /** @return array<Action> */
    public function forOu(): array
    {
        return [
            $this->editDescription(),
            $this->rename(),
            $this->move(),
            $this->details(),
            $this->delete(),
        ];
    }

    /** The same operations for a page header: the first two as buttons, the others in a menu. */
    public static function header(array $actions): array
    {
        return [
            ...array_slice($actions, 0, 2),
            ActionGroup::make(array_slice($actions, 2))
                ->label('More')
                ->icon('heroicon-m-chevron-down')
                ->iconPosition('after')
                ->color('gray')
                ->button(),
        ];
    }

    // ---------------------------------------------------------------- Create

    public function createUser(): Action
    {
        return $this->make('createUser', 'New user', 'heroicon-o-user-plus', 'primary')
            ->modalWidth('4xl')
            ->fillForm(fn (array $arguments) => ['container' => self::container($arguments), 'must_change_password' => true])
            ->schema([
                Section::make([
                    TextInput::make('first_name')->maxLength(64),
                    TextInput::make('last_name')->maxLength(64),
                    TextInput::make('name')->label('Full name')->required()->maxLength(64),
                    self::accountName()->label('Username'),
                    TextInput::make('email')->email()->maxLength(255),
                    TextInput::make('description')->maxLength(255),
                    ...self::passwordFields(),
                    self::containerSelect(),
                    self::objectSelect('groups', ['group']),
                ])->columns(2),
                Section::make([
                    Checkbox::make('must_change_password')->label('User must change password at next logon'),
                    Checkbox::make('password_never_expires'),
                    Checkbox::make('disabled')->label('Account is disabled'),
                ])->columns(3),
            ])
            ->action($this->run('User created', fn (array $data) => self::ad()->createUser($data)));
    }

    public function createGroup(): Action
    {
        return $this->make('createGroup', 'New group', 'heroicon-o-user-group', 'primary')
            ->modalWidth('3xl')
            ->fillForm(fn (array $arguments) => ['container' => self::container($arguments), 'scope' => 'global', 'security' => true])
            ->schema([
                Section::make([
                    TextInput::make('name')->required()->maxLength(64),
                    TextInput::make('email')->email()->maxLength(255),
                    TextInput::make('description')->maxLength(255)->columnSpanFull(),
                    ...self::groupTypeFields(),
                    self::containerSelect(),
                    self::objectSelect('members', ['user', 'group', 'computer']),
                ])->columns(2),
            ])
            ->action($this->run('Group created', fn (array $data) => self::ad()->createGroup($data)));
    }

    public function createOu(): Action
    {
        return $this->make('createOu', 'New organizational unit', 'heroicon-o-folder-plus', 'primary')
            ->modalWidth('xl')
            ->fillForm(fn (array $arguments) => ['container' => self::container($arguments)])
            ->schema([
                TextInput::make('name')->required()->maxLength(64),
                TextInput::make('description')->maxLength(255),
                self::containerSelect(),
            ])
            ->action($this->run('Organizational unit created', fn (array $data) => self::ad()->createOu($data)));
    }

    public function createComputer(): Action
    {
        return $this->make('createComputer', 'New computer', 'heroicon-o-computer-desktop', 'primary')
            ->modalWidth('xl')
            ->fillForm(fn (array $arguments) => ['container' => self::container($arguments)])
            ->schema([
                TextInput::make('name')->required()->maxLength(15)->regex('/^[A-Za-z0-9-]+$/'),
                TextInput::make('description')->maxLength(255),
                self::containerSelect(),
            ])
            ->action($this->run('Computer created', fn (array $data) => self::ad()->createComputer($data)));
    }

    // ------------------------------------------------------------------ Edit

    public function editUser(): Action
    {
        return $this->make('editUser', 'Edit', 'heroicon-o-pencil-square')
            ->modalHeading('Edit user')
            ->modalWidth('4xl')
            ->fillForm(fn (array $arguments, $record) => self::ad()->userFormData(self::guid($arguments, $record)))
            ->schema([
                Tabs::make('user')->tabs([
                    Tabs\Tab::make('General')->columns(2)->schema([
                        TextInput::make('first_name')->maxLength(64),
                        TextInput::make('last_name')->maxLength(64),
                        TextInput::make('display_name')->maxLength(256),
                        TextInput::make('email')->email()->maxLength(255),
                        TextInput::make('phone')->maxLength(64),
                        TextInput::make('mobile')->maxLength(64),
                        TextInput::make('description')->maxLength(1024)->columnSpanFull(),
                    ]),
                    Tabs\Tab::make('Account')->columns(2)->schema([
                        self::accountName()->label('Username'),
                        TextInput::make('upn')->label('User principal name')->maxLength(1024),
                        DatePicker::make('expires_at')->label('Account expires at the end of')->helperText('Empty: never expires'),
                        Grid::make(1)->columnSpan(1)->schema([
                            Checkbox::make('must_change_password')->label('User must change password at next logon'),
                            Checkbox::make('password_never_expires'),
                            Checkbox::make('disabled')->label('Account is disabled'),
                        ]),
                    ]),
                    Tabs\Tab::make('Organization')->columns(2)->schema([
                        TextInput::make('title')->label('Job title')->maxLength(128),
                        TextInput::make('department')->maxLength(64),
                        TextInput::make('company')->maxLength(64),
                        TextInput::make('office')->maxLength(128),
                    ]),
                    Tabs\Tab::make('Profile')->columns(2)->schema([
                        TextInput::make('profile_path')->maxLength(255),
                        TextInput::make('script_path')->label('Logon script')->maxLength(255),
                        TextInput::make('home_directory')->maxLength(255),
                    ]),
                    Tabs\Tab::make('Unix')->columns(2)->schema([
                        TextInput::make('uid_number')->label('UID')->integer()->minValue(0),
                        TextInput::make('gid_number')->label('GID')->integer()->minValue(0),
                        TextInput::make('login_shell')->maxLength(255),
                        TextInput::make('unix_home')->label('Home directory')->maxLength(255),
                    ]),
                ]),
            ])
            ->action($this->run('User updated', fn (array $data, string $guid) => self::ad()->updateUser($guid, $data)));
    }

    public function photo(): Action
    {
        return $this->make('photo', 'Photo', 'heroicon-o-camera')
            ->modalHeading('Profile picture')
            ->modalWidth('xl')
            ->schema(function (array $arguments, $record) {
                $current = self::ad()->photo(self::guid($arguments, $record));

                return [
                    ImageEntry::make('current')
                        ->label('Current picture')
                        ->state($current ? 'data:image/jpeg;base64,'.base64_encode($current) : null)
                        ->circular()
                        ->imageSize(120)
                        ->visible($current !== null),
                    FileUpload::make('photo')
                        ->label('New picture')
                        ->helperText('Cropped to a square and stored in the directory. JPEG, PNG or WebP, at most 10 MB.')
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                        ->maxSize(10240)
                        ->imageEditor()
                        ->imageEditorAspectRatios(['1:1'])
                        ->storeFiles(false)
                        ->required(fn (Get $get) => ! $get('remove'))
                        ->hidden(fn (Get $get) => (bool) $get('remove')),
                    Checkbox::make('remove')
                        ->label('Remove the current picture')
                        ->live()
                        ->visible($current !== null),
                ];
            })
            ->action($this->run('Profile picture updated', fn (array $data, string $guid) => self::ad()
                ->updatePhoto($guid, empty($data['remove']) ? $data['photo']->get() : null)));
    }

    public function editGroup(): Action
    {
        return $this->make('editGroup', 'Edit', 'heroicon-o-pencil-square')
            ->modalHeading('Edit group')
            ->modalWidth('2xl')
            ->fillForm(fn (array $arguments, $record) => self::ad()->groupFormData(self::guid($arguments, $record)))
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('username')->label('Account name')->required()->maxLength(256),
                    TextInput::make('email')->email()->maxLength(255),
                    TextInput::make('description')->maxLength(1024)->columnSpanFull(),
                    ...self::groupTypeFields(),
                ]),
            ])
            ->action($this->run('Group updated', fn (array $data, string $guid) => self::ad()->updateGroup($guid, $data)));
    }

    public function editDescription(): Action
    {
        return $this->make('editDescription', 'Edit', 'heroicon-o-pencil-square')
            ->modalWidth('xl')
            ->fillForm(fn (array $arguments, $record) => [
                'description' => self::ad()->find(self::guid($arguments, $record))->getFirstAttribute('description'),
            ])
            ->schema([TextInput::make('description')->maxLength(1024)])
            ->action($this->run('Object updated', fn (array $data, string $guid) => self::ad()->updateAttributes($guid, $data)));
    }

    public function editComputer(): Action
    {
        return $this->make('editComputer', 'Edit', 'heroicon-o-pencil-square')
            ->modalHeading('Edit computer')
            ->modalWidth('xl')
            ->fillForm(function (array $arguments, $record) {
                $computer = self::ad()->computer(self::guid($arguments, $record));

                return [
                    'description' => $computer->getFirstAttribute('description'),
                    'location' => $computer->getFirstAttribute('location'),
                ];
            })
            ->schema([
                TextInput::make('description')->maxLength(1024),
                TextInput::make('location')->maxLength(1024),
            ])
            ->action($this->run('Computer updated', fn (array $data, string $guid) => self::ad()->updateAttributes($guid, $data)));
    }

    public function rename(): Action
    {
        return $this->make('rename', 'Rename', 'heroicon-o-tag')
            ->modalWidth('xl')
            ->fillForm(fn (array $arguments, $record) => [
                'name' => self::ad()->find(self::guid($arguments, $record))->getFirstAttribute('name'),
            ])
            ->schema([
                TextInput::make('name')->required()->maxLength(64)
                    ->helperText('Changes the name of the object in the directory. The account name stays the same.'),
            ])
            ->action($this->run('Object renamed', fn (array $data, string $guid) => self::ad()->rename($guid, $data['name'])));
    }

    public function move(): Action
    {
        return $this->make('move', 'Move', 'heroicon-o-arrow-right-circle')
            ->modalWidth('2xl')
            ->schema(fn (array $arguments, $record) => [
                self::currentDn(self::guid($arguments, $record)),
                self::containerSelect('Move to')->required(),
            ])
            ->action($this->run('Object moved', fn (array $data, string $guid) => self::ad()->move($guid, $data['container'])));
    }

    // --------------------------------------------------------------- Members

    public function members(): Action
    {
        return $this->make('members', 'Members', 'heroicon-o-users')
            ->modalWidth('2xl')
            ->schema(fn (array $arguments, $record) => [
                self::objectSelect('add', ['user', 'group', 'computer'])->label('Add members'),
                self::currentSelect('remove', fn () => self::ad()->memberOptions(self::guid($arguments, $record)))->label('Remove current members'),
            ])
            ->action($this->run('Members updated', function (array $data, string $guid) {
                self::ad()->addMembers($guid, $data['add'] ?? []);
                self::ad()->removeMembers($guid, $data['remove'] ?? []);
            }));
    }

    public function groups(): Action
    {
        return $this->make('groups', 'Groups', 'heroicon-o-user-group')
            ->modalHeading('Group membership')
            ->modalWidth('2xl')
            ->schema(fn (array $arguments, $record) => [
                self::objectSelect('add', ['group'])->label('Add to groups'),
                self::currentSelect('remove', fn () => self::ad()->groupOptions(self::guid($arguments, $record)))->label('Remove from current groups')
                    ->helperText('The primary group is not listed.'),
            ])
            ->action($this->run('Group membership updated', function (array $data, string $guid) {
                self::ad()->addToGroups($guid, $data['add'] ?? []);
                self::ad()->removeFromGroups($guid, $data['remove'] ?? []);
            }));
    }

    // --------------------------------------------------------------- Account

    public function resetPassword(): Action
    {
        return $this->make('resetPassword', 'Reset password', 'heroicon-o-key', 'warning')
            ->modalWidth('xl')
            ->schema(fn (array $arguments, $record) => [
                self::currentDn(self::guid($arguments, $record)),
                ...self::passwordFields(),
                Checkbox::make('must_change')->label('User must change password at next logon'),
                Checkbox::make('unlock')->label('Unlock the account')->default(true),
            ])
            ->action($this->run('Password updated', fn (array $data, string $guid) => self::ad()
                ->resetPassword($guid, $data['password'], (bool) $data['must_change'], (bool) $data['unlock'])));
    }

    public function unlock(): Action
    {
        return $this->confirm('unlock', 'Unlock', 'heroicon-o-lock-open', 'warning')
            ->action($this->run('Account unlocked', fn (array $data, string $guid) => self::ad()->unlock($guid)));
    }

    public function enable(): Action
    {
        return $this->confirm('enable', 'Enable', 'heroicon-o-check-circle', 'success')
            ->action($this->run('Account enabled', fn (array $data, string $guid) => self::ad()->setEnabled($guid, true)));
    }

    public function disable(): Action
    {
        return $this->confirm('disable', 'Disable', 'heroicon-o-no-symbol', 'warning')
            ->action($this->run('Account disabled', fn (array $data, string $guid) => self::ad()->setEnabled($guid, false)));
    }

    public function resetComputer(): Action
    {
        return $this->confirm('resetComputer', 'Reset account', 'heroicon-o-arrow-path', 'warning')
            ->modalDescription('The computer loses its connection to the domain and has to be joined again.')
            ->action($this->run('Computer account reset', fn (array $data, string $guid) => self::ad()->resetComputer($guid)));
    }

    public function delete(): Action
    {
        return $this->make('delete', 'Delete', 'heroicon-o-trash', 'danger')
            ->modalWidth('xl')
            ->modalDescription('The object is removed from Active Directory. This cannot be undone here.')
            ->modalSubmitActionLabel('Delete')
            ->schema(function (array $arguments, $record) {
                $guid = self::guid($arguments, $record);
                if (! self::ad()->hasChildren($guid)) {
                    return [self::currentDn($guid)];
                }
                $name = (string) self::ad()->find($guid)->getFirstAttribute('name');

                return [
                    self::currentDn($guid),
                    TextInput::make('confirmation')
                        ->label('The object is not empty: everything in it will be deleted too. Type its name to confirm')
                        ->placeholder($name)
                        ->required()
                        ->rule(new In([$name]))
                        ->validationMessages(['in' => 'The name does not match.']),
                ];
            })
            ->action($this->run('Object deleted', fn (array $data, string $guid) => self::ad()
                ->delete($guid, recursive: filled($data['confirmation'] ?? null))));
    }

    public function details(): Action
    {
        return Action::make('details')
            ->label('Attributes')
            ->icon('heroicon-o-document-magnifying-glass')
            ->color('gray')
            ->slideOver()
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(fn (array $arguments, $record) => view('filament.ad.attributes', [
                'attributes' => self::ad()->details(self::guid($arguments, $record)),
            ]));
    }

    /** Read the listing again, for changes that were not made in the panel. */
    public function refresh(): Action
    {
        return Action::make('refresh')
            ->label('Refresh')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->action(function ($livewire) {
                self::ad()->flush();

                try {
                    $livewire->getTable()->getModel()::refreshRows();
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->title('Refresh failed')->body(e(ActiveDirectory::explain($e)))
                        ->danger()->persistent()->send();

                    return;
                }

                $livewire->flushCachedTableRecords();
                Notification::make()->title('List refreshed')->success()->send();
            });
    }

    // --------------------------------------------------------------- Helpers

    private function make(string $name, string $label, string $icon, string $color = 'gray'): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->modalIcon($icon)
            ->color($color)
            ->visible(fn () => self::canManage());
    }

    private function confirm(string $name, string $label, string $icon, string $color): Action
    {
        return $this->make($name, $label, $icon, $color)
            ->requiresConfirmation()
            ->modalDescription(fn (array $arguments, $record) => self::ad()->find(self::guid($arguments, $record))->getDn());
    }

    /** Wrap an operation: authorize, log, report the result and keep the form open if it failed. */
    private function run(string $success, Closure $operation): Closure
    {
        return function ($action, $livewire, array $arguments, array $data, $record = null) use ($success, $operation) {
            abort_unless(self::canManage(), 403);
            $guid = $record?->getKey() ?? $arguments['guid'] ?? '';

            try {
                $operation($data, $guid);
            } catch (Throwable $e) {
                report($e);
                Notification::make()->title('Operation failed')->body(e(ActiveDirectory::explain($e)))
                    ->danger()->persistent()->send();
                $action->halt();
            }

            Log::info("AD: $success", ['by' => auth()->user()->name, 'object' => $guid ?: ($data['name'] ?? null)]);
            Notification::make()->title($success)->success()->send();

            if ($table = $action->getTable()) {
                $table->getModel()::refreshRows();
                $livewire->flushCachedTableRecords();
            } elseif ($livewire instanceof ViewRecord) {
                $record::refreshRows();
                $record::whereKey($guid)->exists()
                    ? $record->refresh()
                    : $action->redirect($livewire::getResource()::getUrl());
            }
        };
    }

    private static function guid(array $arguments, $record): string
    {
        return $record?->getKey() ?? $arguments['guid'] ?? abort(404);
    }

    /** DN of the container an object is created in, when started from the browser. */
    private static function container(array $arguments): ?string
    {
        return isset($arguments['guid']) ? self::ad()->find($arguments['guid'])->getDn() : null;
    }

    private static function currentDn(string $guid): TextEntry
    {
        return TextEntry::make('object')->state(fn () => self::ad()->find($guid)->getDn());
    }

    private static function accountName(): TextInput
    {
        return TextInput::make('username')->required()->maxLength(20)
            ->regex('/^[^"\/\\\\\[\]:;|=,+*?<>@\s]+$/')
            ->validationMessages(['regex' => 'The username contains characters Active Directory does not allow.']);
    }

    private static function passwordFields(): array
    {
        return [
            TextInput::make('password')->password()->revealable()->required()->maxLength(127)
                ->autocomplete('new-password')->confirmed(),
            TextInput::make('password_confirmation')->label('Confirm password')->password()->revealable()
                ->required()->autocomplete('new-password')->dehydrated(false),
        ];
    }

    private static function groupTypeFields(): array
    {
        return [
            Select::make('scope')->required()->selectablePlaceholder(false)->options([
                'global' => 'Global',
                'domain_local' => 'Domain local',
                'universal' => 'Universal',
            ]),
            Toggle::make('security')->label('Security group')->helperText('Off: distribution group')->inline(false),
        ];
    }

    private static function containerSelect(string $label = 'Container'): Select
    {
        return Select::make('container')->label($label)->searchable()->native(false)
            ->options(fn () => self::ad()->containerOptions())
            ->helperText($label === 'Container' ? 'Empty: the root of the domain' : null);
    }

    /** Multi select that searches the directory while typing. */
    private static function objectSelect(string $name, array $types): Select
    {
        return Select::make($name)->multiple()->searchable()
            ->searchPrompt('Type to search the directory')
            ->getSearchResultsUsing(fn (string $search) => self::ad()->options($search, $types))
            ->getOptionLabelsUsing(fn (array $values) => collect($values)
                ->mapWithKeys(fn (string $dn) => [$dn => ActiveDirectory::label(Entry::findOrFail($dn))])->all());
    }

    private static function currentSelect(string $name, Closure $options): Select
    {
        return Select::make($name)->multiple()->searchable()->options($options);
    }
}
