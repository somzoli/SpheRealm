<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use LdapRecord\LdapRecordException;
use LdapRecord\Models\ActiveDirectory\Computer;
use LdapRecord\Models\ActiveDirectory\Entry;
use LdapRecord\Models\ActiveDirectory\Group;
use LdapRecord\Models\ActiveDirectory\OrganizationalUnit;
use LdapRecord\Models\ActiveDirectory\User;
use LdapRecord\Models\Attributes\AccountControl;
use LdapRecord\Models\Attributes\Password;
use LdapRecord\Models\Attributes\Timestamp;
use LdapRecord\Models\Model;

/**
 * Every read and write the admin panel performs on Active Directory objects.
 *
 * Objects are addressed by GUID, which - unlike the DN - survives renames and moves.
 * All lookups are limited to the configured base DN.
 */
class ActiveDirectory
{
    /** Account is locked (msDS-User-Account-Control-Computed). */
    private const COMPUTED_LOCKOUT = 0x10;

    private const GROUP_SECURITY = -2147483648;

    public const GROUP_SCOPES = [
        'global' => 2,
        'domain_local' => 4,
        'universal' => 8,
    ];

    /** Object types that can hold other objects in the browser. */
    public const CONTAINER_TYPES = ['domain', 'ou', 'container'];

    /** Form field => LDAP attribute. */
    public const USER_FIELDS = [
        'first_name' => 'givenname',
        'last_name' => 'sn',
        'display_name' => 'displayname',
        'email' => 'mail',
        'upn' => 'userprincipalname',
        'description' => 'description',
        'phone' => 'telephonenumber',
        'mobile' => 'mobile',
        'title' => 'title',
        'department' => 'department',
        'company' => 'company',
        'office' => 'physicaldeliveryofficename',
        'profile_path' => 'profilepath',
        'script_path' => 'scriptpath',
        'home_directory' => 'homedirectory',
        'uid_number' => 'uidnumber',
        'gid_number' => 'gidnumber',
        'login_shell' => 'loginshell',
        'unix_home' => 'unixhomedirectory',
    ];

    private const LIST_ATTRIBUTES = [
        'objectguid', 'objectclass', 'name', 'description', 'samaccountname', 'mail', 'useraccountcontrol',
        'lockouttime', 'msds-user-account-control-computed', 'iscriticalsystemobject', 'grouptype',
    ];

    // ---------------------------------------------------------------- Lookup

    public static function baseDn(): string
    {
        return (string) config('ldap.connections.'.config('ldap.default').'.base_dn');
    }

    public function find(string $guid): Entry
    {
        return Entry::findByGuidOrFail($guid);
    }

    public function user(string $guid): User
    {
        return User::findByGuidOrFail($guid, ['*', 'msds-user-account-control-computed']);
    }

    public function group(string $guid): Group
    {
        return Group::findByGuidOrFail($guid);
    }

    public function computer(string $guid): Computer
    {
        return Computer::findByGuidOrFail($guid);
    }

    public static function type(Model $entry): string
    {
        $classes = array_map('strtolower', (array) $entry->getAttribute('objectclass'));

        return match (true) {
            in_array('computer', $classes) => 'computer',
            in_array('user', $classes) => 'user',
            in_array('group', $classes) => 'group',
            in_array('organizationalunit', $classes) => 'ou',
            in_array('domaindns', $classes) => 'domain',
            in_array('container', $classes), in_array('builtindomain', $classes) => 'container',
            in_array('contact', $classes) => 'contact',
            default => 'other',
        };
    }

    public static function isLocked(Model $user): bool
    {
        $computed = $user->getRawAttribute('msds-user-account-control-computed')[0] ?? null;

        return $computed !== null
            ? ((int) $computed & self::COMPUTED_LOCKOUT) !== 0
            : (int) ($user->getRawAttribute('lockouttime')[0] ?? 0) > 0;
    }

    /** Split a DN into its first RDN and the DN of its parent, keeping the escaping untouched. */
    public static function splitDn(string $dn): array
    {
        return preg_match('/^((?:[^\\\\,]|\\\\.)+),(.+)$/su', $dn, $m) ? [$m[1], $m[2]] : [$dn, ''];
    }

    /** Nested tree of the domain, its organizational units and containers. */
    public function tree(): array
    {
        return $this->cached('tree', function () {
            $base = Entry::findOrFail(self::baseDn());
            $children = [];

            $folders = Entry::query()
                ->rawFilter('(|(objectClass=organizationalUnit)(objectClass=container)(objectClass=builtinDomain))')
                ->rawFilter('(!(showInAdvancedViewOnly=TRUE))')
                ->select(self::LIST_ATTRIBUTES)
                ->paginate();

            foreach ($folders as $folder) {
                if (strcasecmp($folder->getDn(), $base->getDn()) !== 0) {
                    $children[mb_strtolower(self::splitDn($folder->getDn())[1])][] = $this->summary($folder);
                }
            }

            $attach = function (array $node) use (&$attach, &$children) {
                $nodes = $children[mb_strtolower($node['dn'])] ?? [];
                usort($nodes, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
                $node['children'] = array_map($attach, $nodes);

                return $node;
            };

            return $attach($this->summary($base));
        });
    }

    /** Direct children of a container. */
    public function children(string $guid): array
    {
        return $this->cached("children.$guid", fn () => $this->sorted(
            Entry::in($this->find($guid)->getDn())
                ->list()
                ->rawFilter('(!(showInAdvancedViewOnly=TRUE))')
                ->select(self::LIST_ATTRIBUTES)
                ->paginate()
        ));
    }

    /** Search the whole domain. */
    public function search(string $term, int $limit = 200): array
    {
        return $this->sorted(
            Entry::query()
                ->rawFilter('(|(objectClass=user)(objectClass=group)(objectClass=computer)(objectClass=contact)(objectClass=organizationalUnit))')
                ->rawFilter($this->termFilter($term))
                ->rawFilter('(!(showInAdvancedViewOnly=TRUE))')
                ->select(self::LIST_ATTRIBUTES)
                ->limit($limit)
                ->get()
        );
    }

    /**
     * DN => label options for select fields.
     *
     * @param  array<string>  $types  any of user, group, computer
     */
    public function options(string $term, array $types): array
    {
        $filters = Arr::only([
            'user' => '(&(objectClass=user)(!(objectClass=computer)))',
            'group' => '(objectClass=group)',
            'computer' => '(objectClass=computer)',
        ], $types);

        return Entry::query()
            ->rawFilter('(|'.implode('', $filters).')')
            ->rawFilter($this->termFilter($term))
            ->select(['name', 'samaccountname'])
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Entry $entry) => [$entry->getDn() => self::label($entry)])
            ->sort()
            ->all();
    }

    /** DN => DN options of every container new objects can be placed in. */
    public function containerOptions(): array
    {
        $options = [];
        $walk = function (array $node) use (&$walk, &$options) {
            $options[$node['dn']] = $node['dn'];
            array_walk($node['children'], $walk);
        };
        $walk($this->tree());

        return $options;
    }

    /** DN => label of the direct members of a group. */
    public function memberOptions(string $guid): array
    {
        return $this->linked('memberOf', $this->group($guid)->getDn());
    }

    /** DN => label of the groups an object is a direct member of (without its primary group). */
    public function groupOptions(string $guid): array
    {
        return $this->linked('member', $this->find($guid)->getDn());
    }

    private function linked(string $attribute, string $dn): array
    {
        return Entry::query()
            ->whereEquals($attribute, $dn)
            ->select(['name', 'samaccountname'])
            ->paginate()
            ->mapWithKeys(fn (Entry $entry) => [$entry->getDn() => self::label($entry)])
            ->sort()
            ->all();
    }

    /** Series of the dashboard charts, see AdStatistics. */
    public function statistics(): array
    {
        return $this->cached('statistics', fn () => AdStatistics::summarize(
            ...array_map(
                fn (string $model) => collect($model::query()->select(AdStatistics::ATTRIBUTES)->paginate()),
                [User::class, Computer::class, Group::class],
            )
        ));
    }

    public function summary(Model $entry): array
    {
        $type = self::type($entry);
        $account = in_array($type, ['user', 'computer']);
        $control = (int) $entry->getFirstAttribute('useraccountcontrol');

        return [
            'guid' => $entry->getConvertedGuid(),
            'dn' => $entry->getDn(),
            'type' => $type,
            'name' => $type === 'domain' ? self::domainName() : (string) $entry->getFirstAttribute('name'),
            'account' => $entry->getFirstAttribute('samaccountname'),
            'mail' => $entry->getFirstAttribute('mail'),
            'description' => $entry->getFirstAttribute('description'),
            'disabled' => $account && ($control & AccountControl::ACCOUNTDISABLE),
            'locked' => $type === 'user' && self::isLocked($entry),
            'critical' => $entry->getFirstAttribute('iscriticalsystemobject') === 'TRUE',
        ];
    }

    /** Readable attributes of an object for the details view. */
    public function details(string $guid): array
    {
        $entry = Entry::findByGuidOrFail($guid, ['*', 'msds-user-account-control-computed']);
        $hidden = ['objectguid', 'objectsid', 'unicodepwd', 'jpegphoto', 'thumbnailphoto'];
        $times = ['accountexpires', 'lastlogon', 'lastlogontimestamp', 'lastlogoff', 'pwdlastset', 'badpasswordtime', 'lockouttime'];
        $details = ['objectguid' => [$entry->getConvertedGuid()], 'objectsid' => array_filter([$entry->getConvertedSid()])];

        foreach ($entry->getAttributes() as $name => $values) {
            if (in_array($name, $hidden)) {
                continue;
            }
            $details[$name] = array_map(fn ($value) => match (true) {
                in_array($name, $times) => self::formatFileTime($value),
                ! mb_check_encoding((string) $value, 'UTF-8') => '('.strlen($value).' bytes of binary data)',
                default => (string) $value,
            }, array_values((array) $values));
        }
        ksort($details);

        return array_filter($details);
    }

    // ----------------------------------------------------------------- Users

    public function createUser(array $data): User
    {
        $this->assertContainer($data['container'] ?? null);
        $this->assertAccountNameIsFree($data['username']);
        $this->assertPasswordFlags($data);

        $user = (new User)->inside($data['container'] ?? self::baseDn());
        $user->cn = $data['name'];
        $user->samaccountname = $data['username'];
        $this->fillUser($user, [
            ...$data,
            'display_name' => $data['display_name'] ?? $data['name'],
            'upn' => $data['upn'] ?? $data['username'].'@'.self::domainName(),
        ]);
        $user->unicodePwd = $data['password'];
        // Enabled only after everything else has succeeded.
        $user->useraccountcontrol = AccountControl::NORMAL_ACCOUNT | AccountControl::ACCOUNTDISABLE;
        $user->save();

        return $this->orRollBack($user, function () use ($user, $data) {
            $user->refresh();
            $control = new AccountControl(AccountControl::NORMAL_ACCOUNT);
            empty($data['disabled']) ?: $control->setFlag(AccountControl::ACCOUNTDISABLE);
            empty($data['password_never_expires']) ?: $control->setFlag(AccountControl::DONT_EXPIRE_PASSWORD);
            $user->useraccountcontrol = $control->getValue();
            if (! empty($data['must_change_password'])) {
                $user->pwdlastset = 0;
            }
            $user->save();
            $this->addToGroups($user->getConvertedGuid(), $data['groups'] ?? []);
        });
    }

    public function updateUser(string $guid, array $data): void
    {
        $this->assertPasswordFlags($data);
        $user = $this->user($guid);

        if (isset($data['username']) && strcasecmp($data['username'], $user->getFirstAttribute('samaccountname')) !== 0) {
            $this->assertAccountNameIsFree($data['username']);
        }
        empty($data['username']) ?: $user->samaccountname = $data['username'];
        $this->fillUser($user, $data);

        $control = $user->accountControl();
        foreach (['password_never_expires' => AccountControl::DONT_EXPIRE_PASSWORD, 'disabled' => AccountControl::ACCOUNTDISABLE] as $field => $flag) {
            if (array_key_exists($field, $data)) {
                $data[$field] ? $control->setFlag($flag) : $control->unsetFlag($flag);
            }
        }
        $user->useraccountcontrol = $control->getValue();

        if (array_key_exists('must_change_password', $data) && (bool) $data['must_change_password'] !== $this->mustChangePassword($user)) {
            $user->pwdlastset = $data['must_change_password'] ? 0 : -1;
        }

        $user->save();
        $this->flush();
    }

    /** Current values for the user form. */
    public function userFormData(string $guid): array
    {
        $user = $this->user($guid);
        $data = [
            'username' => $user->getFirstAttribute('samaccountname'),
            'disabled' => $user->isDisabled(),
            'password_never_expires' => $user->accountControl()->hasFlag(AccountControl::DONT_EXPIRE_PASSWORD),
            'must_change_password' => $this->mustChangePassword($user),
            // Expiry is stored as the first moment the account is no longer valid.
            'expires_at' => $user->accountexpires instanceof Carbon
                ? $user->accountexpires->copy()->subSecond()->toDateString()
                : null,
        ];
        foreach (self::USER_FIELDS as $field => $attribute) {
            $data[$field] = $user->getFirstAttribute($attribute);
        }

        return $data;
    }

    public function resetPassword(string $guid, string $password, bool $mustChange = false, bool $unlock = false): void
    {
        $user = $this->user($guid);
        $this->assertPasswordFlags([
            'must_change_password' => $mustChange,
            'password_never_expires' => $user->accountControl()->hasFlag(AccountControl::DONT_EXPIRE_PASSWORD),
        ]);
        $user->unicodePwd = $password;
        $user->save();

        $user->refresh();
        $user->setAttribute('pwdlastset', $mustChange ? 0 : -1);
        if ($unlock && (int) ($user->getRawAttribute('lockouttime')[0] ?? 0) > 0) {
            $user->setAttribute('lockouttime', 0);
        }
        $user->save();
        $this->flush();
    }

    public function unlock(string $guid): void
    {
        $user = $this->user($guid);
        $user->setAttribute('lockouttime', 0);
        $user->save();
        $this->flush();
    }

    /** JPEG data of the profile picture. */
    public function photo(string $guid): ?string
    {
        $user = $this->user($guid);

        return $user->getFirstAttribute('jpegphoto') ?: $user->getFirstAttribute('thumbnailphoto') ?: null;
    }

    /** Store an image as the profile picture, or remove the picture. */
    public function updatePhoto(string $guid, ?string $image): void
    {
        $jpeg = $image === null ? null : ProfilePhoto::toJpeg($image);
        $user = $this->user($guid);
        // Programs read one or the other, so both hold the same picture.
        $user->setAttribute('jpegphoto', $jpeg);
        $user->setAttribute('thumbnailphoto', $jpeg);
        $user->save();
        $this->flush();
    }

    private function fillUser(User $user, array $data): void
    {
        foreach (self::USER_FIELDS as $field => $attribute) {
            if (array_key_exists($field, $data)) {
                $user->setAttribute($attribute, filled($data[$field]) ? $data[$field] : null);
            }
        }
        if (array_key_exists('expires_at', $data)) {
            filled($data['expires_at'])
                ? $user->setAttribute('accountexpires', Carbon::parse($data['expires_at'])->startOfDay()->addDay())
                : $user->setRawAttribute('accountexpires', [(string) Timestamp::WINDOWS_INT_MAX]);
        }
    }

    private function mustChangePassword(User $user): bool
    {
        return (string) ($user->getRawAttribute('pwdlastset')[0] ?? '') === '0'
            && $user->accountControl()->doesntHaveFlag(AccountControl::DONT_EXPIRE_PASSWORD);
    }

    // ---------------------------------------------------------------- Groups

    public function createGroup(array $data): Group
    {
        $this->assertContainer($data['container'] ?? null);
        $account = filled($data['username'] ?? null) ? $data['username'] : $data['name'];
        $this->assertAccountNameIsFree($account);

        $group = (new Group)->inside($data['container'] ?? self::baseDn());
        $group->cn = $data['name'];
        $group->samaccountname = $account;
        $group->description = $data['description'] ?? null;
        $group->mail = $data['email'] ?? null;
        $group->grouptype = $this->groupType($data);
        $group->save();

        return $this->orRollBack($group, function () use ($group, $data) {
            $group->refresh();
            $this->addMembers($group->getConvertedGuid(), $data['members'] ?? []);
        });
    }

    public function updateGroup(string $guid, array $data): void
    {
        $group = $this->group($guid);
        if (strcasecmp($data['username'], $group->getFirstAttribute('samaccountname')) !== 0) {
            $this->assertAccountNameIsFree($data['username']);
        }
        $group->samaccountname = $data['username'];
        $group->description = filled($data['description'] ?? null) ? $data['description'] : null;
        $group->mail = filled($data['email'] ?? null) ? $data['email'] : null;

        // Built-in groups carry extra type bits: leave the value alone unless it was changed.
        $current = $this->groupFormData($guid);
        if (isset($data['scope']) && ($data['scope'] !== $current['scope'] || (bool) $data['security'] !== $current['security'])) {
            $group->grouptype = $this->groupType($data);
        }
        $group->save();
        $this->flush();
    }

    public function groupFormData(string $guid): array
    {
        $group = $this->group($guid);
        $type = (int) $group->getFirstAttribute('grouptype');

        return [
            'username' => $group->getFirstAttribute('samaccountname'),
            'description' => $group->getFirstAttribute('description'),
            'email' => $group->getFirstAttribute('mail'),
            'scope' => array_search($type & 0xE, self::GROUP_SCOPES) ?: 'global',
            'security' => $type < 0,
        ];
    }

    public function addMembers(string $groupGuid, array $dns): void
    {
        $group = $this->group($groupGuid);
        foreach ($dns as $dn) {
            $group->members()->attach(Entry::findOrFail($dn));
        }
        $this->flush();
    }

    public function removeMembers(string $groupGuid, array $dns): void
    {
        $group = $this->group($groupGuid);
        foreach ($dns as $dn) {
            $group->members()->detach(Entry::findOrFail($dn));
        }
        $this->flush();
    }

    public function addToGroups(string $guid, array $groupDns): void
    {
        $entry = $this->find($guid);
        foreach ($groupDns as $dn) {
            Group::findOrFail($dn)->members()->attach($entry);
        }
        $this->flush();
    }

    public function removeFromGroups(string $guid, array $groupDns): void
    {
        $entry = $this->find($guid);
        foreach ($groupDns as $dn) {
            Group::findOrFail($dn)->members()->detach($entry);
        }
        $this->flush();
    }

    private function groupType(array $data): int
    {
        return self::GROUP_SCOPES[$data['scope'] ?? 'global'] | (($data['security'] ?? true) ? self::GROUP_SECURITY : 0);
    }

    // ----------------------------------------- Organizational units, computers

    public function createOu(array $data): OrganizationalUnit
    {
        $this->assertContainer($data['container'] ?? null);

        $ou = (new OrganizationalUnit)->inside($data['container'] ?? self::baseDn());
        $ou->ou = $data['name'];
        $ou->description = $data['description'] ?? null;
        $ou->save();
        // Load the GUID the server generated.
        $ou->refresh();
        $this->flush();

        return $ou;
    }

    public function createComputer(array $data): Computer
    {
        $this->assertContainer($data['container'] ?? null);
        $name = strtoupper($data['name']);
        $this->assertAccountNameIsFree($name.'$');

        $computer = (new Computer)->inside($data['container'] ?? self::baseDn());
        $computer->cn = $name;
        $computer->samaccountname = $name.'$';
        $computer->description = $data['description'] ?? null;
        $computer->useraccountcontrol = AccountControl::WORKSTATION_TRUST_ACCOUNT | AccountControl::PASSWD_NOTREQD;
        $computer->save();
        // Load the GUID the server generated.
        $computer->refresh();
        $this->flush();

        return $computer;
    }

    /** Reset the machine password to its default, so the computer can be joined again. */
    public function resetComputer(string $guid): void
    {
        $computer = $this->computer($guid);
        $computer->addModification($computer->newBatchModification(
            'unicodepwd',
            LDAP_MODIFY_BATCH_REPLACE,
            [Password::encode(strtolower(rtrim($computer->getFirstAttribute('samaccountname'), '$')))],
        ));
        $computer->save();
        $this->flush();
    }

    /** Update the plain attributes (description, location) of any object. */
    public function updateAttributes(string $guid, array $data): void
    {
        $entry = $this->find($guid);
        foreach (Arr::only($data, ['description', 'location']) as $attribute => $value) {
            $entry->setAttribute($attribute, filled($value) ? $value : null);
        }
        $entry->save();
        $this->flush();
    }

    // ------------------------------------------------------------ Any object

    public function setEnabled(string $guid, bool $enabled): void
    {
        $entry = $this->find($guid);
        if (! in_array(self::type($entry), ['user', 'computer'])) {
            throw new InvalidArgumentException('Only accounts can be enabled or disabled.');
        }
        $control = new AccountControl((int) $entry->getFirstAttribute('useraccountcontrol'));
        $enabled ? $control->unsetFlag(AccountControl::ACCOUNTDISABLE) : $control->setFlag(AccountControl::ACCOUNTDISABLE);
        $entry->useraccountcontrol = $control->getValue();
        $entry->save();
        $this->flush();
    }

    public function rename(string $guid, string $name): void
    {
        $entry = $this->find($guid);
        $this->assertNotProtected($entry);
        $attribute = explode('=', self::splitDn($entry->getDn())[0], 2)[0];
        $entry->rename($attribute.'='.ldap_escape($name, '', LDAP_ESCAPE_DN), self::splitDn($entry->getDn())[1]);
        $this->flush();
    }

    public function move(string $guid, string $containerDn): void
    {
        $this->assertContainer($containerDn);
        $entry = $this->find($guid);
        $this->assertNotProtected($entry);
        if (str_ends_with(mb_strtolower(','.$containerDn), mb_strtolower(','.$entry->getDn()))) {
            throw new InvalidArgumentException('An object cannot be moved into itself.');
        }
        $entry->rename(self::splitDn($entry->getDn())[0], $containerDn);
        $this->flush();
    }

    public function hasChildren(string $guid): bool
    {
        return Entry::in($this->find($guid)->getDn())->list()->limit(1)->get(['name'])->isNotEmpty();
    }

    public function delete(string $guid, bool $recursive = false): void
    {
        $entry = $this->find($guid);
        $this->assertNotProtected($entry);

        if ($this->hasChildren($guid)) {
            if (! $recursive) {
                throw new InvalidArgumentException('The object is not empty. Confirm that its content should be deleted too.');
            }
            $critical = Entry::in($entry->getDn())->whereEquals('isCriticalSystemObject', 'TRUE')->limit(1)->get(['name']);
            if ($critical->isNotEmpty()) {
                throw new InvalidArgumentException('The object contains critical system objects and cannot be deleted.');
            }
        }

        try {
            $entry->delete($recursive);
        } finally {
            // A recursive delete can fail half way, so the cache is stale either way.
            $this->flush();
        }
    }

    // --------------------------------------------------------------- Helpers

    public static function domainName(): string
    {
        preg_match_all('/dc=([^,]+)/i', self::baseDn(), $matches);

        return implode('.', $matches[1]);
    }

    public static function label(Model $entry): string
    {
        $name = (string) $entry->getFirstAttribute('name');
        $account = $entry->getFirstAttribute('samaccountname');

        return $account && $account !== $name ? "$name ($account)" : $name;
    }

    public static function formatFileTime(mixed $value): string
    {
        if (in_array((string) $value, ['', '0', (string) Timestamp::WINDOWS_INT_MAX])) {
            return 'Never';
        }
        $date = (new Timestamp(Timestamp::TYPE_WINDOWS_INT))->toDateTime($value);

        return $date instanceof Carbon ? $date->toDateTimeString() : (string) $value;
    }

    /** Human readable reason of a failed operation. */
    public static function explain(\Throwable $e): string
    {
        if (! $e instanceof LdapRecordException || ! ($error = $e->getDetailedError())) {
            return $e->getMessage();
        }

        $hint = match ($error->getErrorCode()) {
            16 => 'The object was changed in the meantime. Refresh the list and try again.',
            19, 53 => 'The directory refused the change. A password may not meet the domain policy, or the value is not allowed.',
            50 => 'The LDAP account has no permission for this operation, or the object is protected from accidental deletion.',
            66 => 'The object is not empty.',
            68 => 'An object with this name already exists here.',
            default => $error->getErrorMessage(),
        };

        return trim($hint.' ['.$error->getDiagnosticMessage().']', ' []');
    }

    /** Forget cached listings, so changes are visible immediately. */
    public function flush(): void
    {
        Cache::forever('ad.version', uniqid('', true));
    }

    /** Remember a listing until it expires or the directory is changed from the panel. */
    public function cached(string $key, \Closure $callback): array
    {
        return Cache::remember('ad.'.Cache::get('ad.version', '0').'.'.$key, (int) config('ldap.cache.ttl', 300), $callback);
    }

    private function sorted(iterable $entries): array
    {
        $order = array_flip(['ou', 'container', 'group', 'user', 'computer', 'contact', 'other']);
        $items = collect($entries)->map(fn (Entry $entry) => $this->summary($entry))->all();
        usort($items, fn ($a, $b) => [$order[$a['type']] ?? 9, mb_strtolower($a['name'])] <=> [$order[$b['type']] ?? 9, mb_strtolower($b['name'])]);

        return $items;
    }

    private function termFilter(string $term): string
    {
        $term = ldap_escape(trim($term), '', LDAP_ESCAPE_FILTER);

        return "(|(name=*$term*)(sAMAccountName=*$term*)(displayName=*$term*)(mail=*$term*)(description=*$term*))";
    }

    /** Remove a just created object when finishing it fails, so no half-made account is left behind. */
    private function orRollBack(Model $entry, \Closure $callback): Model
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            try {
                $entry->delete();
            } catch (LdapRecordException $cleanup) {
                report($cleanup);
            }
            throw $e;
        } finally {
            $this->flush();
        }

        return $entry;
    }

    private function assertAccountNameIsFree(string $account): void
    {
        if (Entry::query()->whereEquals('samaccountname', $account)->exists()) {
            throw new InvalidArgumentException("The account name \"$account\" is already in use.");
        }
    }

    private function assertPasswordFlags(array $data): void
    {
        if (! empty($data['must_change_password']) && ! empty($data['password_never_expires'])) {
            throw new InvalidArgumentException('"User must change password" and "Password never expires" cannot be combined.');
        }
    }

    private function assertContainer(?string $dn): void
    {
        if (blank($dn)) {
            return;
        }
        if (! str_ends_with(mb_strtolower(','.$dn), mb_strtolower(','.self::baseDn()))) {
            throw new InvalidArgumentException('The target is outside of the managed domain.');
        }
        if (! in_array(self::type(Entry::findOrFail($dn)), self::CONTAINER_TYPES)) {
            throw new InvalidArgumentException('The target is not a container.');
        }
    }

    private function assertNotProtected(Entry $entry): void
    {
        if (strcasecmp($entry->getDn(), self::baseDn()) === 0 || $entry->getFirstAttribute('iscriticalsystemobject') === 'TRUE') {
            throw new InvalidArgumentException('This is a critical system object and cannot be renamed, moved or deleted.');
        }
    }
}
