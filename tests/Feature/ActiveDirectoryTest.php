<?php

namespace Tests\Feature;

use App\Services\ActiveDirectory;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use LdapRecord\Container;
use LdapRecord\Models\ActiveDirectory\Entry;
use Tests\TestCase;

/**
 * Writes to a real directory, so it only runs when AD_TEST=1 is set.
 * Point the LDAP_* variables at a throwaway domain controller, never at production.
 */
class ActiveDirectoryTest extends TestCase
{
    private const PASSWORD = 'Sup3r.Secret-pw';

    private ActiveDirectory $ad;

    private string $root;

    private string $rootDn;

    protected function setUp(): void
    {
        parent::setUp();
        if (env('AD_TEST') != '1') {
            $this->markTestSkipped('Set AD_TEST=1 and use a throwaway domain controller.');
        }
        $this->ad = new ActiveDirectory;
        $ou = $this->ad->createOu(['name' => 'SpheRealm teszt, Győr '.uniqid(), 'description' => 'árvíztűrő']);
        $this->root = $ou->getConvertedGuid();
        $this->rootDn = $ou->getDn();
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            $this->ad->delete($this->root, true);
        }
        parent::tearDown();
    }

    private function newUser(array $data = []): string
    {
        return $this->ad->createUser([
            'username' => 'u'.substr(uniqid(), -10),
            'name' => 'Kovács, Éva '.uniqid(),
            'password' => self::PASSWORD,
            'email' => 'eva@lab.test',
            'container' => $this->rootDn,
            ...$data,
        ])->getConvertedGuid();
    }

    private function canLogIn(string $guid, string $password): bool
    {
        $upn = $this->ad->user($guid)->getFirstAttribute('userprincipalname');

        return Container::getConnection('ldap')->auth()->attempt($upn, $password);
    }

    private function names(string $guid): array
    {
        return array_column($this->ad->children($guid), 'name');
    }

    public function test_user_lifecycle(): void
    {
        $guid = $this->newUser(['first_name' => 'Éva', 'password_never_expires' => true]);
        $this->assertTrue($this->canLogIn($guid, self::PASSWORD));

        $data = $this->ad->userFormData($guid);
        $this->assertSame('Éva', $data['first_name']);
        $this->assertTrue($data['password_never_expires']);
        $this->assertNull($data['expires_at']);

        $this->ad->updateUser($guid, [...$data, 'title' => 'Mérnök', 'first_name' => null, 'expires_at' => '2099-05-10', 'password_never_expires' => false, 'must_change_password' => true]);
        $data = $this->ad->userFormData($guid);
        $this->assertSame('Mérnök', $data['title']);
        $this->assertNull($data['first_name']);
        $this->assertSame('2099-05-10', $data['expires_at']);
        $this->assertTrue($data['must_change_password']);

        $this->ad->resetPassword($guid, 'An0ther.Secret-pw');
        $this->assertTrue($this->canLogIn($guid, 'An0ther.Secret-pw'));
        $this->assertFalse($this->ad->userFormData($guid)['must_change_password']);

        $this->ad->setEnabled($guid, false);
        $this->assertFalse($this->canLogIn($guid, 'An0ther.Secret-pw'));
        $this->ad->setEnabled($guid, true);

        $this->ad->updateUser($guid, [...$data, 'must_change_password' => false, 'expires_at' => null]);
        $this->assertNull($this->ad->userFormData($guid)['expires_at']);

        $this->ad->rename($guid, 'Új Név+=, "x"');
        $this->assertContains('Új Név+=, "x"', $this->names($this->root));
        $this->assertNotEmpty($this->ad->details($guid));

        $this->ad->delete($guid);
        $this->assertNotContains('Új Név+=, "x"', $this->names($this->root));
    }

    public function test_rejected_password_leaves_no_account_and_reports_an_error(): void
    {
        try {
            $this->newUser(['password' => 'x']);
            $this->fail('A weak password has to be refused.');
        } catch (\LdapRecord\LdapRecordException $e) {
            $this->assertStringContainsString('policy', ActiveDirectory::explain($e));
        }
        $this->assertSame([], $this->ad->children($this->root));

        // A failure after the object exists rolls it back.
        try {
            $this->newUser(['groups' => ['CN=missing,'.$this->rootDn]]);
            $this->fail('An unknown group has to be refused.');
        } catch (\Throwable) {
        }
        $this->assertSame([], $this->ad->children($this->root));
    }

    public function test_unlock(): void
    {
        $domain = Entry::findOrFail(ActiveDirectory::baseDn());
        $original = $domain->getRawAttribute('lockoutthreshold')[0] ?? '0';
        $domain->setAttribute('lockoutthreshold', '2');
        $domain->save();

        try {
            $guid = $this->newUser();
            for ($i = 0; $i < 4; $i++) {
                $this->canLogIn($guid, 'wrong');
            }
            $this->assertTrue(ActiveDirectory::isLocked($this->ad->user($guid)));
            $this->assertTrue($this->ad->children($this->root)[0]['locked']);

            $this->ad->unlock($guid);
            $this->assertFalse(ActiveDirectory::isLocked($this->ad->user($guid)));
            $this->assertTrue($this->canLogIn($guid, self::PASSWORD));
        } finally {
            $domain->setAttribute('lockoutthreshold', $original);
            $domain->save();
        }
    }

    public function test_groups_and_membership(): void
    {
        $user = $this->newUser();
        $userDn = $this->ad->find($user)->getDn();
        $group = $this->ad->createGroup(['name' => 'Csoport '.uniqid(), 'scope' => 'universal', 'security' => false, 'members' => [$userDn], 'container' => $this->rootDn]);
        $guid = $group->getConvertedGuid();
        $groupDn = $this->ad->find($guid)->getDn();

        $this->assertSame([$userDn], array_column($this->ad->members($guid), 'dn'));
        $this->assertSame([$groupDn], array_column($this->ad->groups($user), 'dn'));
        $form = $this->ad->groupFormData($guid);
        $this->assertSame('universal', $form['scope']);
        $this->assertFalse($form['security']);

        $this->ad->updateGroup($guid, [...$form, 'security' => true, 'email' => 'g@lab.test']);
        $this->assertTrue($this->ad->groupFormData($guid)['security']);

        $this->ad->removeFromGroups($user, [$groupDn]);
        $this->assertSame([], $this->ad->members($guid));
        $this->ad->addToGroups($user, [$groupDn]);
        $this->ad->removeMembers($guid, [$userDn]);
        $this->assertSame([], $this->ad->groups($user));
        $this->assertContains($userDn, array_column($this->ad->search('Kovács', types: ['user']), 'dn'));
        $this->assertSame([], array_filter($this->ad->search('Kovács', types: ['group']), fn ($item) => $item['type'] !== 'group'));
    }

    public function test_organizational_units_computers_and_tree(): void
    {
        $a = $this->ad->createOu(['name' => 'A, á', 'container' => $this->rootDn]);
        $b = $this->ad->createOu(['name' => 'B', 'container' => $this->rootDn]);
        $pc = $this->ad->createComputer(['name' => 'pc'.substr(uniqid(), -8), 'container' => $a->getDn()])->getConvertedGuid();

        $root = collect($this->ad->tree()['children'])->firstWhere('guid', $this->root);
        $this->assertSame(['A, á', 'B'], array_column($root['children'], 'name'));

        $this->ad->resetComputer($pc);
        $this->ad->setEnabled($pc, false);
        $this->ad->updateAttributes($pc, ['description' => 'Iroda', 'location' => 'Győr']);
        $this->assertTrue((bool) $this->ad->children($a->getConvertedGuid())[0]['disabled']);

        $this->ad->move($a->getConvertedGuid(), $b->getDn());
        $this->assertSame(['A, á'], $this->names($b->getConvertedGuid()));

        $this->assertThrows(fn () => $this->ad->move($b->getConvertedGuid(), $this->ad->find($a->getConvertedGuid())->getDn()), InvalidArgumentException::class);
        $this->assertThrows(fn () => $this->ad->delete($b->getConvertedGuid()), InvalidArgumentException::class);
        $this->ad->delete($b->getConvertedGuid(), true);
        $this->assertSame([], $this->names($this->root));
    }

    public function test_system_objects_are_protected(): void
    {
        $admins = collect($this->ad->search('Domain Admins'))->firstWhere('name', 'Domain Admins');
        $this->assertThrows(fn () => $this->ad->delete($admins['guid']), InvalidArgumentException::class);
        $this->assertThrows(fn () => $this->ad->createOu(['name' => 'x', 'container' => 'DC=elsewhere,DC=test']), InvalidArgumentException::class);
        Cache::flush();
    }
}
