<?php

namespace Tests\Feature;

use App\Filament\Pages\AdBrowser;
use App\Filament\Pages\Settings;
use App\Filament\Resources\UsersResource\Pages\ManageUsers;
use App\Filament\Support\DirectoryTree;
use App\Models\User;
use App\Services\ActiveDirectory;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use LdapRecord\Models\ActiveDirectory\Entry;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The tree that picks containers and objects. Needs no directory, and uses a database in memory. */
class DirectoryTreeTest extends TestCase
{
    private TreeDirectory $ad;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'ldap.connections.'.config('ldap.default').'.base_dn' => 'DC=lab,DC=test',
        ]);
        $this->artisan('migrate');
        Model::clearBootedModels();
        $this->app->instance(ActiveDirectory::class, $this->ad = new TreeDirectory);
        $user = User::create(['name' => 'tester', 'email' => 'tester@lab.test', 'password' => 'x']);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user, 'web');
    }

    private function field($page, string $name): DirectoryTree
    {
        return $page->instance()->getSchema('mountedActionSchema0')->getFlatFields(withHidden: true)[$name];
    }

    public function test_objects_are_moved_to_a_container_of_the_tree(): void
    {
        $page = Livewire::test(AdBrowser::class)->mountAction('move', ['guid' => 'ou-office'])->assertOk();
        $tree = $this->field($page, 'container')->getTree();
        $this->assertSame(['Építés, Győr', 'Users'], array_column($tree['root']['children'], 'name'));
        $this->assertFalse($tree['picksObjects']);
        $this->assertSame('ou=iroda,ou=építés\, győr,dc=lab,dc=test', $tree['except']);
        $this->assertSame($tree['root']['children'][0]['key'], $tree['exceptParent']);

        $page->callMountedAction()->assertHasActionErrors(['container' => 'required']);
        $page->setActionData(['container' => 'CN=Users,DC=lab,DC=test'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([['ou-office', 'CN=Users,DC=lab,DC=test']], $this->ad->moves);
    }

    public function test_new_objects_start_in_the_opened_container(): void
    {
        Livewire::test(AdBrowser::class)
            ->mountAction('createUser', ['guid' => 'ou-office'])
            ->assertActionDataSet(['container' => 'OU=Iroda,OU=Építés\, Győr,DC=lab,DC=test'])
            ->call('unmountAction')
            ->mountAction('createOu')
            ->assertActionDataSet(['container' => 'DC=lab,DC=test']);
    }

    public function test_only_the_wanted_types_are_offered(): void
    {
        $page = Livewire::test(AdBrowser::class)->mountAction('groups', ['guid' => 'user-eva']);
        $add = $this->field($page, 'add');
        $this->assertSame(['Domain Admins'], array_column($add->getObjectsForJs('cn-users')['items'], 'name'));
        $this->assertSame(['Domain Admins'], array_column($add->getSearchResultsForJs('a')['items'], 'name'));
        // The current groups come with the page.
        $this->assertSame(['CN=Domain Admins,CN=Users,DC=lab,DC=test'], array_column($this->field($page, 'remove')->getTree()['fixed'], 'dn'));

        $page = Livewire::test(AdBrowser::class)->mountAction('members', ['guid' => 'group-admins']);
        $this->assertSame(['Domain Admins', 'Kovács Éva (eva)'], array_column($this->field($page, 'add')->getObjectsForJs('cn-users')['items'], 'name'));
    }

    public function test_the_browser_side_can_read_the_objects(): void
    {
        $page = Livewire::test(AdBrowser::class)->mountAction('groups', ['guid' => 'user-eva']);
        $page->call('callSchemaComponentMethod', $this->field($page, 'add')->getKey(), 'getObjectsForJs', ['guid' => 'cn-users']);
        $this->assertSame('CN=Domain Admins,CN=Users,DC=lab,DC=test', $page->effects['returns'][0]['items'][0]['dn']);
    }

    public function test_an_unreachable_directory_is_reported_in_the_form(): void
    {
        $page = Livewire::test(AdBrowser::class);
        $this->ad->down = true;
        $page->mountAction('createOu')->assertOk();
        $this->assertSame(['error' => 'No answer'], $this->field($page, 'container')->getTree());
    }

    public function test_groups_of_the_settings_can_be_picked(): void
    {
        Livewire::test(Settings::class)
            ->callAction(TestAction::make('pick_ldap_servers')->schemaComponent('ldap_servers'), ['group' => 'CN=Domain Admins,CN=Users,DC=lab,DC=test'])
            ->assertHasNoActionErrors()
            ->assertSchemaStateSet(['ldap_servers' => 'CN=Domain Admins,CN=Users,DC=lab,DC=test']);
    }

    public function test_the_group_of_the_user_import_is_picked_in_the_tree(): void
    {
        auth()->user()->givePermissionTo(Permission::findOrCreate('ViewAny:User', 'web'));
        $page = Livewire::test(ManageUsers::class)->mountTableAction('importgroup')->assertOk();
        $this->assertTrue($this->field($page, 'name')->getTree()['picksObjects']);
        $page->callMountedTableAction()->assertHasTableActionErrors(['name' => 'required']);
    }
}

class TreeDirectory extends ActiveDirectory
{
    public bool $down = false;

    public array $moves = [];

    private function object(string $guid, string $type, string $dn, ?string $account = null, array $children = []): array
    {
        return [
            'guid' => $guid, 'dn' => $dn, 'type' => $type, 'account' => $account,
            'name' => $type === 'domain' ? 'lab.test' : stripslashes(explode('=', self::splitDn($dn)[0], 2)[1]),
            'mail' => null, 'description' => null, 'disabled' => false, 'locked' => false, 'critical' => false,
            'children' => $children,
        ];
    }

    private function objects(): array
    {
        return [
            $this->object('group-admins', 'group', 'CN=Domain Admins,CN=Users,DC=lab,DC=test', 'Domain Admins'),
            $this->object('user-eva', 'user', 'CN=Kovács Éva,CN=Users,DC=lab,DC=test', 'eva'),
        ];
    }

    public function tree(): array
    {
        $this->down && throw new RuntimeException('No answer');

        return $this->object('domain', 'domain', 'DC=lab,DC=test', null, [
            $this->object('ou-build', 'ou', 'OU=Építés\, Győr,DC=lab,DC=test', null, [
                $this->object('ou-office', 'ou', 'OU=Iroda,OU=Építés\, Győr,DC=lab,DC=test'),
            ]),
            $this->object('cn-users', 'container', 'CN=Users,DC=lab,DC=test'),
        ]);
    }

    public function children(string $guid): array
    {
        return $guid === 'cn-users' ? $this->objects() : [];
    }

    public function search(string $term, int $limit = 200, array $types = []): array
    {
        return array_values(array_filter($this->objects(), fn (array $object) => in_array($object['type'], $types)));
    }

    public function groups(string $guid): array
    {
        return [$this->objects()[0]];
    }

    public function members(string $guid): array
    {
        return [$this->objects()[1]];
    }

    public function find(string $guid): Entry
    {
        $all = [...$this->objects(), $this->tree(), ...$this->tree()['children'], ...$this->tree()['children'][0]['children']];

        return (new Entry)->setDn(collect($all)->firstWhere('guid', $guid)['dn']);
    }

    public function move(string $guid, string $containerDn): void
    {
        $this->moves[] = [$guid, $containerDn];
    }
}
