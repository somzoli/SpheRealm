<?php

namespace Tests\Feature;

use App\Filament\Pages\Dns;
use App\Models\User;
use App\Services\ActiveDirectory;
use App\Services\DnsZones;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use LdapRecord\Container;
use LdapRecord\LdapRecordException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Creates and deletes zones. Same requirements as AdPanelTest. */
class DnsTest extends TestCase
{
    use DatabaseTransactions;

    private DnsZones $dns;

    private string $zone;

    private string $name;

    private string $reverse;

    protected function setUp(): void
    {
        if (getenv('AD_TEST') !== '1') {
            $this->markTestSkipped('Set AD_TEST=1 and use a throwaway domain controller.');
        }
        parent::setUp();
        $this->signIn(admin: true);
        $this->dns = app(DnsZones::class);
        $this->name = uniqid('zone').'.test';
        $this->zone = $this->dns->createZone(['name' => $this->name]);
        $this->reverse = $this->dns->createZone(['name' => '198.51.'.random_int(0, 255).'.0/24']);
    }

    protected function tearDown(): void
    {
        foreach ([$this->zone ?? null, $this->reverse ?? null] as $guid) {
            if ($guid && collect($this->dns->zones())->contains('guid', $guid)) {
                $this->dns->deleteZone($guid);
            }
        }
        parent::tearDown();
    }

    private function signIn(bool $admin): void
    {
        $name = uniqid('dns');
        $user = User::create(['name' => $name, 'realname' => $name, 'email' => "$name@lab.test", 'password' => 'x']);
        $admin && $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user, 'web');
    }

    /** @return array<string> "name type data" of every record except SOA and NS of the zone itself */
    private function listed(?string $zone = null): array
    {
        return collect($this->dns->records($zone ?? $this->zone))
            ->reject(fn (array $row) => $row['name'] === '@' && in_array($row['type'], ['SOA', 'NS']))
            ->map(fn (array $row) => "{$row['name']} {$row['type']} {$row['data']}")->values()->all();
    }

    private function row(string $name, string $type): array
    {
        return collect($this->dns->records($this->zone))->first(fn (array $row) => $row['name'] === $name && $row['type'] === $type)
            ?? $this->fail("$name $type is missing.");
    }

    /** A host address in the reverse zone. */
    private function address(int $host): string
    {
        return DnsZones::addressOf("$host.".$this->dns->zone($this->reverse)['name']);
    }

    private function refused(\Closure $operation, string $reason): void
    {
        try {
            $operation();
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());

            return;
        }
        $this->fail("Not refused: $reason");
    }

    public function test_new_zone_is_complete_and_its_properties_can_be_changed(): void
    {
        $zone = $this->dns->zone($this->zone);
        $this->assertSame([2, false, 168, true, false], [$zone['updates'], $zone['aging'], $zone['refresh'], $zone['editable'], $zone['critical']]);
        $this->assertSame(['NS', 'SOA'], array_values(array_unique(array_column($this->dns->records($this->zone), 'type'))));
        $this->refused(fn () => $this->dns->createZone(['name' => strtoupper($this->name)]), 'already exists');

        $this->dns->updateZone($this->zone, ['updates' => 0, 'aging' => true, 'no_refresh' => 24, 'refresh' => 48]);
        $zone = $this->dns->zone($this->zone);
        $this->assertSame([0, true, 24, 48], [$zone['updates'], $zone['aging'], $zone['no_refresh'], $zone['refresh']]);

        $domain = collect($this->dns->zones())->firstWhere('name', ActiveDirectory::domainName());
        $this->refused(fn () => $this->dns->deleteZone($domain['guid']), 'cannot be deleted');
    }

    public function test_every_type_of_record(): void
    {
        $records = [
            ['a', 'A', ['address' => '192.0.2.1'], '192.0.2.1'],
            ['a', 'AAAA', ['address' => '2001:DB8:0::1'], '2001:db8::1'],
            ['b.c', 'CNAME', ['target' => 'a.example.com.'], 'a.example.com'],
            ['@', 'MX', ['preference' => 10, 'target' => 'mail.example.com'], '10 mail.example.com'],
            ['@', 'TXT', ['text' => "v=spf1 -all\nő"], 'v=spf1 -all ő'],
            ['_sip._tcp', 'SRV', ['priority' => 1, 'weight' => 2, 'port' => 5060, 'target' => 'a.example.com'], '1 2 5060 a.example.com'],
            ['sub', 'NS', ['target' => 'ns.example.com'], 'ns.example.com'],
            ['*', 'A', ['address' => '192.0.2.9'], '192.0.2.9'],
        ];
        foreach ($records as [$name, $type, $fields, $text]) {
            $this->dns->createRecord($this->zone, ['name' => $name, 'type' => $type, 'ttl' => 60, ...$fields]);
            $this->assertSame([$text, 60], [$this->row($name, $type)['data'], $this->row($name, $type)['ttl']]);
        }
        $this->assertCount(count($records), $this->listed());

        $this->refused(fn () => $this->dns->createRecord($this->zone, ['name' => 'A', 'type' => 'A', 'address' => '192.0.2.1']), 'already exists');
        $this->refused(fn () => $this->dns->createRecord($this->zone, ['name' => 'a', 'type' => 'CNAME', 'target' => 'x.y']), 'alias');
        $this->refused(fn () => $this->dns->createRecord($this->zone, ['name' => 'b.c', 'type' => 'A', 'address' => '192.0.2.1']), 'alias');
        $this->refused(fn () => $this->dns->createRecord($this->zone, ['name' => 'd', 'type' => 'CNAME', 'target' => 'www']), 'full host name');
        $this->refused(fn () => $this->dns->deleteRecords($this->zone, $this->dns->records($this->zone)), 'SOA');
    }

    public function test_changes_keep_other_records_and_increase_the_serial_number(): void
    {
        $this->dns->createRecord($this->zone, ['name' => 'w', 'type' => 'A', 'address' => '192.0.2.1']);
        $this->dns->createRecord($this->zone, ['name' => 'w', 'type' => 'A', 'address' => '192.0.2.2', 'dynamic' => true]);
        $serial = $this->row('@', 'SOA')['fields']['serial'];
        $first = $this->row('w', 'A');

        $this->dns->updateRecord($this->zone, $first, ['address' => '192.0.2.3', 'ttl' => 5]);
        $this->assertSame(['w A 192.0.2.2', 'w A 192.0.2.3'], $this->listed());
        $this->assertGreaterThan($serial, $this->row('@', 'SOA')['fields']['serial']);
        $this->assertNotNull($this->row('w', 'A')['refreshed']);

        // The old value is gone: nothing may be overwritten.
        try {
            $this->dns->updateRecord($this->zone, $first, ['address' => '192.0.2.4']);
            $this->fail('A stale record was overwritten.');
        } catch (LdapRecordException $e) {
            $this->assertStringContainsString('in the meantime', ActiveDirectory::explain($e));
        }

        $this->dns->updateRecord($this->zone, $this->row('w', 'A'), ['name' => 'v']);
        $this->assertSame(['v A 192.0.2.2', 'w A 192.0.2.3'], $this->listed());

        $soa = $this->row('@', 'SOA');
        $this->dns->updateRecord($this->zone, $soa, ['responsible' => 'me@example.com', 'serial' => 1, 'expire' => 99]);
        $changed = $this->row('@', 'SOA')['fields'];
        $this->assertSame(['me.example.com', 99, $soa['fields']['serial'] + 1], [$changed['responsible'], $changed['expire'], $changed['serial']]);
    }

    public function test_deleted_name_is_marked_for_the_servers_and_can_be_used_again(): void
    {
        $create = fn () => $this->dns->createRecord($this->zone, ['name' => 'w', 'type' => 'A', 'address' => '192.0.2.1']);
        $create();
        $this->dns->deleteRecords($this->zone, [$this->row('w', 'A')]);
        $this->assertSame([], $this->listed());
        $node = Container::getConnection('ldap')->query()->setBaseDn('DC=w,'.$this->dns->zone($this->zone)['dn'])->read()->get()[0];
        $this->assertSame('TRUE', $node['dnstombstoned'][0]);

        $create();
        $this->assertSame(['w A 192.0.2.1'], $this->listed());
    }

    public function test_pointers_follow_their_host(): void
    {
        $this->refused(fn () => $this->dns->createRecord($this->zone, ['name' => 'w', 'type' => 'A', 'address' => '203.0.113.1', 'ptr' => true]), 'no reverse lookup zone');
        $this->assertSame([], $this->listed());

        $this->dns->createRecord($this->zone, ['name' => 'w', 'type' => 'A', 'address' => $this->address(5), 'ptr' => true]);
        $this->assertSame(["5 PTR w.$this->name"], $this->listed($this->reverse));
        $this->dns->updateRecord($this->zone, $this->row('w', 'A'), ['address' => $this->address(6), 'name' => 'x', 'ptr' => true]);
        $this->assertSame(["6 PTR x.$this->name"], $this->listed($this->reverse));
        $this->dns->deleteRecords($this->zone, [$this->row('x', 'A')], ptr: true);
        $this->assertSame([], $this->listed($this->reverse));
    }

    public function test_page_manages_zones_and_records(): void
    {
        $page = Livewire::test(Dns::class)->assertOk()->assertSee(ActiveDirectory::domainName())
            ->call('openZone', $this->zone)->assertSee('Dynamic updates: secure only');

        $page->callTableAction('createRecord', null, ['type' => 'A', 'name' => 'www', 'address' => 'nem cim', 'ttl' => 60])
            ->assertHasTableActionErrors(['address'])->call('unmountAction');
        foreach ([['type' => 'A', 'address' => $this->address(7), 'ptr' => true], ['type' => 'TXT', 'text' => 'hello world'], ['type' => 'MX', 'preference' => 5, 'target' => 'mail.example.com']] as $fields) {
            $page->callTableAction('createRecord', null, ['name' => 'www', 'ttl' => 60, ...$fields])
                ->assertHasNoTableActionErrors()->assertNotified('Record created');
        }
        $page->assertSee($this->address(7))->assertSee('hello world')->assertSee('5 mail.example.com');
        $this->assertSame(["7 PTR www.$this->name"], $this->listed($this->reverse));

        $page->searchTable('hello')->assertSee('hello world')->assertDontSee('5 mail.example.com')->searchTable('');
        $page->filterTable('type', ['MX'])->assertDontSee('hello world')->assertSee('5 mail.example.com')->resetTableFilters();

        $page->callTableAction('editRecord', $this->row('www', 'TXT')['key'], ['text' => 'changed'])
            ->assertHasNoTableActionErrors()->assertNotified('Record updated')->assertSee('changed');
        $page->callTableAction('editRecord', $this->row('@', 'SOA')['key'], ['refresh' => 1234])->assertHasNoTableActionErrors();
        $this->assertSame(1234, $this->row('@', 'SOA')['fields']['refresh']);
        $page->callTableAction('createRecord', null, ['type' => 'CNAME', 'name' => 'www', 'target' => 'a.example.com', 'ttl' => 60])
            ->assertNotified('Operation failed')->assertActionMounted(TestAction::make('createRecord')->table())->call('unmountAction');

        $page->callTableAction('deleteRecord', $this->row('www', 'TXT')['key'])->assertNotified('Record deleted')->assertDontSee('changed');
        $page->set('tableRecordsPerPage', 25)
            ->callTableBulkAction('deleteRecords', [$this->row('www', 'A')['key'], $this->row('www', 'MX')['key']], ['ptr' => true])
            ->assertNotified('Records deleted');
        $this->assertSame([], $this->listed());
        $this->assertSame([], $this->listed($this->reverse));

        $page->callAction('editZone', ['aging' => true, 'no_refresh' => 10, 'refresh' => 20, 'updates' => 1])
            ->assertHasNoActionErrors()->assertSee('Aging is on');
        $page->callAction('deleteZone', ['confirmation' => 'nem ez'])->assertHasActionErrors(['confirmation'])->call('unmountAction');
        $page->callAction('deleteZone', ['confirmation' => $this->name])->assertHasNoActionErrors()->assertDontSee($this->name);

        $page->callAction('createZone', ['kind' => 'forward', 'name' => $this->name, 'scope' => 'forest', 'updates' => 0])
            ->assertHasNoActionErrors()->assertSee('All DNS servers in the forest');
        $this->zone = collect($this->dns->zones())->firstWhere('name', $this->name)['guid'];
        $page->assertSet('zone', $this->zone);
    }

    public function test_record_changed_while_its_form_was_open_is_not_overwritten(): void
    {
        $this->dns->createRecord($this->zone, ['name' => 'w', 'type' => 'A', 'address' => '192.0.2.1']);
        $row = $this->row('w', 'A');
        $page = Livewire::test(Dns::class)->call('openZone', $this->zone)->mountTableAction('editRecord', $row['key']);
        $this->dns->updateRecord($this->zone, $row, ['address' => '192.0.2.2']);
        $page->setTableActionData(['address' => '192.0.2.3'])->callMountedTableAction()->assertNotified('Operation failed');
        $this->assertSame(['w A 192.0.2.2'], $this->listed());
    }

    public function test_only_super_admins_can_change_dns(): void
    {
        $this->signIn(admin: false);
        Livewire::test(Dns::class)->assertForbidden();

        auth()->user()->givePermissionTo(Permission::findOrCreate('View:Dns', 'web'));
        $ns = $this->row('@', 'NS')['key'];
        Livewire::test(Dns::class)->call('openZone', $this->zone)->assertOk()->assertSee('hostmaster.'.$this->name)
            ->assertActionHidden('createZone')->assertActionHidden('editZone')->assertActionHidden('deleteZone')
            ->assertTableActionHidden('createRecord')->assertTableActionHidden('editRecord', $ns)->assertTableActionHidden('deleteRecord', $ns)
            ->assertTableBulkActionHidden('deleteRecords');
    }

    public function test_unreachable_directory_is_reported(): void
    {
        $real = Container::getConnection('ldap');
        app(ActiveDirectory::class)->flush();
        Container::addConnection(new \LdapRecord\Connection(['hosts' => ['127.0.0.1'], 'port' => 1, 'username' => 'x', 'password' => 'x', 'base_dn' => 'DC=x']), 'ldap');
        try {
            Livewire::test(Dns::class)->assertOk()->assertSee('DNS data is not available');
        } finally {
            Container::addConnection($real, 'ldap');
        }
    }
}
