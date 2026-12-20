<?php

namespace Tests\Feature;

use App\Filament\Resources\AdGroupsResource\Pages\ViewAdGroups;
use App\Filament\Resources\AdOrganizationalUnitsResource\Pages\ViewAdOrganizationalUnits;
use App\Filament\Resources\AdUsersResource;
use App\Filament\Resources\AdUsersResource\Pages\ViewAdUser;
use App\Models\AdGroups;
use App\Models\AdOrganizationalUnits;
use App\Models\AdUsers;
use App\Models\User;
use App\Services\ActiveDirectory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use LdapRecord\Models\ActiveDirectory\Entry;
use Livewire\Livewire;
use Tests\TestCase;

/** The header of the view pages offers the operations of the listings. Needs no directory, and uses a database in memory. */
class AdViewPageTest extends TestCase
{
    private FakeDirectory $ad;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate');
        Model::clearBootedModels();
        $this->app->instance(ActiveDirectory::class, $this->ad = new FakeDirectory);
        $this->signIn(admin: true);
    }

    private function signIn(bool $admin): void
    {
        $this->actingAs((new PanelUser)->forceFill(['id' => 1, 'name' => 'tester', 'admin' => $admin]), 'web');
    }

    public function test_user_page_offers_and_runs_the_operations(): void
    {
        $page = Livewire::test(ViewAdUser::class, ['record' => 'guid'])->assertOk();
        foreach (['editUser', 'resetPassword', 'photo', 'disable', 'groups', 'rename', 'move', 'details', 'delete'] as $action) {
            $page->assertActionVisible($action);
        }
        $page->assertActionHidden('enable')->assertActionHidden('unlock');

        // The page follows the change.
        $page->callAction('disable')->assertHasNoActionErrors()->assertNotified('Account disabled')
            ->assertActionHidden('disable')->assertActionVisible('enable');

        $page->callAction('delete')->assertRedirect(AdUsersResource::getUrl());
    }

    public function test_profile_picture_can_be_changed_and_removed(): void
    {
        $page = Livewire::test(ViewAdUser::class, ['record' => 'guid']);
        $page->callAction('photo', [])->assertHasActionErrors(['photo' => 'required'])->call('unmountAction');
        $page->callAction('photo', ['photo' => UploadedFile::fake()->create('a.pdf', 5, 'application/pdf')])
            ->assertHasActionErrors(['photo'])->call('unmountAction');

        $page->callAction('photo', ['photo' => UploadedFile::fake()->image('a.png', 300, 200)])->assertHasNoActionErrors();
        $this->assertSame('image/png', getimagesizefromstring($this->ad->picture)['mime']);

        $page->callAction('photo', ['remove' => true])->assertHasNoActionErrors();
        $this->assertNull($this->ad->picture);
    }

    public function test_group_and_ou_pages_offer_the_operations(): void
    {
        foreach ([
            ViewAdGroups::class => ['editGroup', 'members', 'groups', 'rename', 'move', 'details', 'delete'],
            ViewAdOrganizationalUnits::class => ['editDescription', 'rename', 'move', 'details', 'delete'],
        ] as $class => $actions) {
            $page = Livewire::test($class, ['record' => 'guid'])->assertOk();
            foreach ($actions as $action) {
                $page->assertActionVisible($action);
            }
        }
    }

    public function test_others_can_only_look(): void
    {
        $this->signIn(admin: false);
        Livewire::test(ViewAdUser::class, ['record' => 'guid'])->assertOk()
            ->assertActionVisible('details')
            ->assertActionHidden('editUser')->assertActionHidden('photo')->assertActionHidden('delete');
    }
}

class FakeDirectory extends ActiveDirectory
{
    public string $active = 'True';

    public bool $deleted = false;

    public ?string $picture = null;

    public function cached(string $key, \Closure $callback): array
    {
        return $this->deleted ? [] : [['id' => 'guid', 'name' => 'Kiss Ödön'] + match ($key) {
            'rows.'.class_basename(AdUsers::class) => ['active' => $this->active, 'locked' => 'False'],
            'rows.'.class_basename(AdGroups::class), 'rows.'.class_basename(AdOrganizationalUnits::class) => [],
        }];
    }

    public function find(string $guid): Entry
    {
        return (new Entry)->setDn('CN=Kiss Ödön,DC=lab,DC=test');
    }

    public function hasChildren(string $guid): bool
    {
        return false;
    }

    public function setEnabled(string $guid, bool $enabled): void
    {
        $this->active = $enabled ? 'True' : 'False';
    }

    public function delete(string $guid, bool $recursive = false): void
    {
        $this->deleted = true;
    }

    public function photo(string $guid): ?string
    {
        return $this->picture;
    }

    public function updatePhoto(string $guid, ?string $image): void
    {
        $this->picture = $image;
    }
}

class PanelUser extends User
{
    public function hasRole($roles, ?string $guard = null): bool
    {
        return $this->admin;
    }

    public function can($abilities, $arguments = []): bool
    {
        return true;
    }
}
