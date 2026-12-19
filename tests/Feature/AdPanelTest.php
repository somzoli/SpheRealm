<?php

namespace Tests\Feature;

use App\Filament\Pages\AdBrowser;
use App\Filament\Resources\AdGroupsResource\Pages\ListAdGroups;
use App\Filament\Resources\AdOrganizationalUnitsResource\Pages\ListAdOrganizationalUnits;
use App\Filament\Resources\AdUsersResource\Pages\ListAdUsers;
use App\Models\AdGroups;
use App\Models\AdOrganizationalUnits;
use App\Models\AdUsers;
use App\Models\User;
use App\Services\ActiveDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Drives the AD forms of the panel. Same requirements as ActiveDirectoryTest, plus a migrated database. */
class AdPanelTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = ['password' => 'Sup3r.Secret-pw', 'password_confirmation' => 'Sup3r.Secret-pw'];

    private ActiveDirectory $ad;

    private string $root;

    private string $rootDn;

    protected function setUp(): void
    {
        if (getenv('AD_TEST') !== '1') {
            $this->markTestSkipped('Set AD_TEST=1 and use a throwaway domain controller.');
        }
        parent::setUp();
        $this->signIn(admin: true);
        $this->ad = new ActiveDirectory;
        $ou = $this->ad->createOu(['name' => 'Panel teszt '.uniqid()]);
        [$this->root, $this->rootDn] = [$ou->getConvertedGuid(), $this->ad->find($ou->getConvertedGuid())->getDn()];
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            $this->ad->delete($this->root, true);
        }
        parent::tearDown();
    }

    private function signIn(bool $admin): void
    {
        $name = uniqid('panel');
        $user = User::create(['name' => $name, 'realname' => $name, 'email' => "$name@lab.test", 'password' => 'x']);
        foreach (['ad::users', 'ad::groups', 'ad::organizational::units'] as $resource) {
            $user->givePermissionTo(Permission::findOrCreate("view_any_$resource", 'web'));
        }
        if ($admin) {
            $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        }
        $this->actingAs($user, 'web'); // the guard of the panel
    }

    private function item(string $name): array
    {
        return collect($this->ad->children($this->root))->firstWhere('name', $name) ?? $this->fail("$name is missing.");
    }

    public function test_browser_offers_every_operation(): void
    {
        $page = Livewire::test(AdBrowser::class)->call('select', $this->root)->assertSee('This container is empty.');
        $in = ['guid' => $this->root];
        $login = 'p'.substr(uniqid(), -10);

        $page->callAction('createOu', ['name' => 'Belső'], $in)->assertHasNoActionErrors()->assertSee('Belső');
        $page->callAction('createGroup', ['name' => "G$login"], $in)->assertHasNoActionErrors();
        $page->callAction('createComputer', ['name' => "C$login"], $in)->assertHasNoActionErrors();
        $groupDn = $this->ad->find($this->item("G$login")['guid'])->getDn();
        $page->callAction('createUser', ['name' => 'Kiss Ödön', 'username' => $login, 'groups' => [$groupDn], ...self::PASSWORD], $in)
            ->assertHasNoActionErrors()->assertSee('Kiss Ödön');

        $user = ['guid' => $this->item('Kiss Ödön')['guid']];
        $group = ['guid' => $this->item("G$login")['guid']];
        $computer = ['guid' => $this->item(strtoupper("C$login"))['guid']];
        $this->assertTrue($this->ad->userFormData($user['guid'])['must_change_password']);
        $this->assertSame([$groupDn], array_keys($this->ad->groupOptions($user['guid'])));

        $page->callAction('editUser', ['title' => 'Főnök'], $user)->assertHasNoActionErrors();
        $this->assertSame('Főnök', $this->ad->userFormData($user['guid'])['title']);
        $page->callAction('editGroup', ['scope' => 'universal'], $group)->assertHasNoActionErrors();
        $page->callAction('editComputer', ['location' => 'Raktár'], $computer)->assertHasNoActionErrors();
        $page->callAction('resetComputer', [], $computer)->assertHasNoActionErrors();

        $page->callAction('resetPassword', [...self::PASSWORD, 'password_confirmation' => 'other'], $user)->assertHasActionErrors(['password']);
        $page->call('unmountAction');
        $page->callAction('resetPassword', self::PASSWORD, $user)->assertHasNoActionErrors();
        $page->callAction('disable', [], $user);
        $this->assertTrue((bool) $this->item('Kiss Ödön')['disabled']);
        $page->callAction('enable', [], $user)->callAction('unlock', [], $user);
        $this->assertFalse((bool) $this->item('Kiss Ödön')['disabled']);

        $page->callAction('groups', ['remove' => [$groupDn]], $user)->assertHasNoActionErrors();
        $this->assertSame([], $this->ad->groupOptions($user['guid']));
        $userDn = $this->ad->find($user['guid'])->getDn();
        $page->callAction('members', ['add' => [$userDn]], $group)->assertHasNoActionErrors();
        $this->assertSame([$userDn], array_keys($this->ad->memberOptions($group['guid'])));

        $page->callAction('rename', ['name' => 'Nagy Ödön'], $user)->assertHasNoActionErrors()->assertSee('Nagy Ödön');
        $page->mountAction('details', $user)->assertSee($login)->call('unmountAction');

        $inner = ['guid' => $this->item('Belső')['guid']];
        $page->callAction('move', ['container' => $this->ad->find($inner['guid'])->getDn()], $user)->assertHasNoActionErrors();
        $this->assertSame(['Nagy Ödön'], array_column($this->ad->children($inner['guid']), 'name'));

        // A container that is not empty needs its name as confirmation.
        $page->callAction('delete', ['confirmation' => 'nem ez'], $inner)->assertHasActionErrors(['confirmation']);
        $page->call('unmountAction');
        $page->callAction('delete', ['confirmation' => 'Belső'], $inner)->assertHasNoActionErrors()->assertDontSee('Belső');
        $page->callAction('delete', [], $group)->callAction('delete', [], $computer)->assertSee('This container is empty.');

        $page->set('search', 'Domain Admins')->assertSee('Search results')->assertSee('Domain Admins');
    }

    public function test_failed_operation_is_reported_and_keeps_the_form_open(): void
    {
        Livewire::test(AdBrowser::class)
            ->callAction('createUser', [
                'name' => 'Gyenge', 'username' => 'gyenge', 'password' => 'a', 'password_confirmation' => 'a',
            ], ['guid' => $this->root])
            ->assertNotified('Operation failed')
            ->assertActionMounted('createUser');
        $this->assertSame([], $this->ad->children($this->root));
    }

    public function test_tables_manage_objects_by_guid(): void
    {
        $login = 't'.substr(uniqid(), -10);
        $users = Livewire::test(ListAdUsers::class)->assertOk()
            ->callTableAction('createUser', null, ['name' => "Aaa $login", 'username' => $login, 'container' => $this->rootDn, ...self::PASSWORD])
            ->assertHasNoTableActionErrors();
        $guid = $this->item("Aaa $login")['guid'];
        $record = AdUsers::findOrFail($guid);
        $users->searchTable($login)->assertCanSeeTableRecords([$record])
            ->callTableAction('editUser', $record, ['department' => 'IT'])->assertHasNoTableActionErrors()
            ->callTableAction('disable', $record)->assertHasNoTableActionErrors();
        $this->assertSame('IT', $this->ad->userFormData($guid)['department']);
        $this->assertSame('False', AdUsers::findOrFail($guid)->active);
        $users->callTableAction('delete', $record)->assertHasNoTableActionErrors();
        $this->assertNull(AdUsers::find($guid));

        Livewire::test(ListAdGroups::class)
            ->callTableAction('createGroup', null, ['name' => "G$login", 'container' => $this->rootDn])->assertHasNoTableActionErrors()
            ->searchTable("G$login")
            ->callTableAction('editGroup', AdGroups::findOrFail($this->item("G$login")['guid']), ['description' => 'új'])->assertHasNoTableActionErrors();
        $this->assertSame('új', $this->item("G$login")['description']);

        Livewire::test(ListAdOrganizationalUnits::class)
            ->callTableAction('createOu', null, ['name' => "O$login", 'container' => $this->rootDn])->assertHasNoTableActionErrors()
            ->searchTable("O$login")
            ->callTableAction('rename', AdOrganizationalUnits::findOrFail($this->item("O$login")['guid']), ['name' => "P$login"])->assertHasNoTableActionErrors();
        $this->item("P$login");
    }

    public function test_only_super_admins_can_change_the_directory(): void
    {
        $this->signIn(admin: false);
        Livewire::test(AdBrowser::class)->assertForbidden();

        auth()->user()->givePermissionTo(Permission::findOrCreate('page_AdBrowser', 'web'));
        Livewire::test(AdBrowser::class)->call('select', $this->root)
            ->assertOk()->assertActionHidden('createUser')->assertActionHidden('delete')
            ->call('mountAction', 'delete', ['guid' => $this->root])->call('callMountedAction');
        $this->assertNotEmpty($this->ad->find($this->root));
    }
}
