<?php

namespace App\Services;

use InvalidArgumentException;
use LdapRecord\Container;
use LdapRecord\LdapRecordException;
use LdapRecord\Models\Attributes\Guid;
use LdapRecord\Query\Builder;

/**
 * Every read and write the admin panel performs on DNS zones that are stored in Active Directory.
 *
 * The directory is the database of the DNS servers, so only LDAP access is needed. Windows servers
 * pick changes up when they poll the directory (every 3 minutes by default), Samba uses them at once.
 */
class DnsZones
{
    /** Where a zone is stored, which decides which servers it is replicated to. */
    public const SCOPES = [
        'domain' => 'All DNS servers in the domain',
        'forest' => 'All DNS servers in the forest',
        'legacy' => 'All domain controllers in the domain',
    ];

    public const UPDATES = [0 => 'None', 2 => 'Secure only', 1 => 'Nonsecure and secure'];

    public const TYPE_PRIMARY = 1;

    private const TYPES = [0 => 'Cache', 1 => 'Primary', 2 => 'Secondary', 3 => 'Stub', 4 => 'Conditional forwarder'];

    /** Ids of the dNSProperty values ([MS-DNSP] 2.3.2.1.1). */
    private const PROPERTY_TYPE = 0x01;

    private const PROPERTY_UPDATES = 0x02;

    private const PROPERTY_NO_REFRESH = 0x10;

    private const PROPERTY_REFRESH = 0x20;

    private const PROPERTY_AGING = 0x40;

    private const PROPERTY_AGING_SINCE = 0x12;

    private const PROPERTY_MASTERS = 0x81;

    /** LDAP result: the value to be removed does not exist (any more). */
    private const NO_SUCH_ATTRIBUTE = 16;

    /** LDAP result: the server does not hold this partition. */
    private const REFERRAL = 10;

    public function __construct(private readonly ActiveDirectory $ad) {}

    // ----------------------------------------------------------------- Zones

    /** @return array<array<string, mixed>> */
    public function zones(): array
    {
        return $this->ad->cached('dns.zones', function () {
            $zones = [];
            foreach ($this->containers() as $scope => $container) {
                foreach ($this->search($container, '(objectClass=dnsZone)', ['objectguid', 'name', 'dnsproperty']) as $entry) {
                    $name = $entry['name'][0];
                    // Root hints, the cache, trust anchors and zones that are being deleted.
                    if ($name !== 'RootDNSServers' && ! str_starts_with($name, '..')) {
                        $zones[] = $this->describeZone($entry, $name, $scope);
                    }
                }
            }
            usort($zones, fn ($a, $b) => [$a['reverse'], $a['name']] <=> [$b['reverse'], $b['name']]);

            return $zones;
        });
    }

    public function zone(string $guid): array
    {
        return collect($this->zones())->firstWhere('guid', $guid)
            ?? throw new InvalidArgumentException('The zone does not exist (any more).');
    }

    private function describeZone(array $entry, string $name, string $scope): array
    {
        $properties = [];
        foreach (self::values($entry, 'dnsproperty') as $raw) {
            [$id, $data] = self::decodeProperty($raw);
            $properties[$id] = $data;
        }
        $number = fn (int $id, int $default) => isset($properties[$id])
            ? unpack('V', str_pad($properties[$id], 4, "\0"))[1]
            : $default;
        $type = $number(self::PROPERTY_TYPE, self::TYPE_PRIMARY);
        $masters = str_split(substr($properties[self::PROPERTY_MASTERS] ?? '', 4), 4);

        return [
            'guid' => (new Guid($entry['objectguid'][0]))->getValue(),
            'dn' => $entry['dn'],
            'name' => $name,
            'reverse' => self::isReverse($name),
            'scope' => self::SCOPES[$scope] ?? $scope,
            'type' => self::TYPES[$type] ?? "Type $type",
            'editable' => $type === self::TYPE_PRIMARY,
            'critical' => strcasecmp($name, $this->domain()) === 0 || str_starts_with(strtolower($name), '_msdcs.'),
            'updates' => $number(self::PROPERTY_UPDATES, 0),
            'aging' => (bool) $number(self::PROPERTY_AGING, 0),
            'no_refresh' => $number(self::PROPERTY_NO_REFRESH, 168),
            'refresh' => $number(self::PROPERTY_REFRESH, 168),
            'masters' => array_map('inet_ntop', array_filter($masters, fn (string $ip) => strlen($ip) === 4)),
        ];
    }

    /**
     * The name of a reverse zone can be given as a network (192.168.1.0/24).
     *
     * @param  array{name: string, scope?: string, updates?: int, aging?: bool, no_refresh?: int, refresh?: int}  $data
     */
    public function createZone(array $data): string
    {
        $name = str_contains($data['name'], '/') && ! str_contains(strtolower($data['name']), '.arpa')
            ? self::reverseZoneName($data['name'])
            : strtolower(rtrim(trim($data['name']), '.'));
        if (strlen($name) > 253 || ! preg_match('/^[a-z0-9_\/-]{1,63}(\.[a-z0-9_\/-]{1,63})*$/', $name)) {
            throw new InvalidArgumentException("\"$name\" is not a valid zone name.");
        }
        $this->ad->flush();
        if (collect($this->zones())->contains(fn (array $zone) => strcasecmp($zone['name'], $name) === 0)) {
            throw new InvalidArgumentException("The zone \"$name\" already exists.");
        }
        $container = $this->containers()[$data['scope'] ?? 'domain']
            ?? throw new InvalidArgumentException('The directory has no such DNS partition.');

        $dn = 'DC='.ldap_escape($name, '', LDAP_ESCAPE_DN).','.$container;
        $server = $this->root()['server'];
        $records = [DnsRecord::make('SOA', [
            'primary' => $server, 'responsible' => "hostmaster.$name", 'serial' => 1,
            'refresh' => 900, 'retry' => 600, 'expire' => 86400, 'minimum' => 3600,
        ])->encode()];
        foreach ($this->nameServers() as $nameServer) {
            $records[] = DnsRecord::make('NS', ['target' => $nameServer])->encode();
        }

        $this->query()->insert($dn, [
            'objectclass' => ['top', 'dnsZone'],
            'dnsproperty' => [
                self::encodeProperty(self::PROPERTY_TYPE, pack('V', self::TYPE_PRIMARY)),
                ...array_values($this->settings($data)),
            ],
        ]);
        try {
            $this->query()->insert("DC=@,$dn", ['objectclass' => ['top', 'dnsNode'], 'dnsrecord' => $records]);
        } catch (LdapRecordException $e) {
            $this->query()->delete($dn);
            throw $e;
        } finally {
            $this->ad->flush();
        }

        return collect($this->zones())->firstWhere('name', $name)['guid'];
    }

    /** Change dynamic updates and aging. */
    public function updateZone(string $guid, array $data): void
    {
        $zone = $this->primary($guid);
        $settings = $this->settings([...$zone, ...$data], $zone['aging']);
        $old = [];
        foreach (self::values($this->read($zone['dn'], ['dnsproperty']), 'dnsproperty') as $raw) {
            if (isset($settings[self::decodeProperty($raw)[0]])) {
                $old[] = $raw;
            }
        }
        $this->change($zone['dn'], 'dNSProperty', $old, array_values($settings));
        $this->ad->flush();
    }

    /** @return array<int, string> encoded properties by id */
    private function settings(array $data, bool $wasAging = false): array
    {
        $aging = ! empty($data['aging']);
        $updates = (int) ($data['updates'] ?? 2);
        if (! isset(self::UPDATES[$updates])) {
            throw new InvalidArgumentException('Unknown kind of dynamic updates.');
        }
        $values = [
            self::PROPERTY_UPDATES => pack('C', $updates),
            self::PROPERTY_NO_REFRESH => pack('V', (int) ($data['no_refresh'] ?? 168)),
            self::PROPERTY_REFRESH => pack('V', (int) ($data['refresh'] ?? 168)),
            self::PROPERTY_AGING => pack('V', $aging ? 1 : 0),
        ];
        // Nothing is scavenged before a refresh interval has passed since aging was turned on.
        if ($aging !== $wasAging) {
            $values[self::PROPERTY_AGING_SINCE] = pack('V', $aging ? DnsRecord::currentHour() : 0);
        }
        foreach ($values as $id => $value) {
            $values[$id] = self::encodeProperty($id, $value);
        }

        return $values;
    }

    public function deleteZone(string $guid): void
    {
        $zone = $this->zone($guid);
        if ($zone['critical']) {
            throw new InvalidArgumentException('The domain controllers depend on this zone, so it cannot be deleted.');
        }
        try {
            foreach ($this->search($zone['dn'], '(objectClass=*)', ['name']) as $node) {
                $this->query()->delete($node['dn']);
            }
            $this->query()->delete($zone['dn']);
        } finally {
            $this->ad->flush();
        }
    }

    // --------------------------------------------------------------- Records

    /** @return array<array<string, mixed>> */
    public function records(string $zoneGuid): array
    {
        $zone = $this->zone($zoneGuid);

        return $this->ad->cached("dns.records.$zoneGuid", function () use ($zone) {
            $rows = [];
            foreach ($this->search($zone['dn'], '(objectClass=dnsNode)', ['name', 'dnsrecord', 'dnstombstoned']) as $entry) {
                foreach ($this->live($entry) as $raw => $record) {
                    $name = (string) $entry['name'][0];
                    $fqdn = self::fqdn($name, $zone);
                    $rows[] = [
                        'key' => sha1(strtolower($name)."\0".$raw),
                        'name' => $name,
                        'fqdn' => $fqdn,
                        'address' => $zone['reverse'] ? self::addressOf($fqdn) : null,
                        'type' => $record->typeName(),
                        'data' => $record->text(),
                        'ttl' => $record->ttl,
                        'refreshed' => $record->refreshedAt()?->toDateTimeString(),
                        'fields' => $record->fields(),
                        // Hexadecimal, because the cache may only take text.
                        'raw' => bin2hex($raw),
                    ];
                }
            }
            usort($rows, fn ($a, $b) => ($b['name'] === '@') <=> ($a['name'] === '@')
                ?: strnatcasecmp($a['name'], $b['name'])
                ?: strcmp($a['type'], $b['type'])
                ?: strnatcasecmp($a['data'], $b['data']));

            return $rows;
        });
    }

    /**
     * @param  array<string, mixed>  $data  name, type, ttl, dynamic, ptr and the fields of the type
     */
    public function createRecord(string $zoneGuid, array $data): void
    {
        $zone = $this->primary($zoneGuid);
        $name = self::nodeName($data['name'] ?? '@', $zone);
        $type = $data['type'];
        if ($type === 'SOA') {
            throw new InvalidArgumentException('A zone has exactly one SOA record.');
        }
        $record = $this->build($type, $name, $data);
        $ptr = ! empty($data['ptr']) && in_array($type, ['A', 'AAAA']);
        $ptr && $this->reverseZoneFor($record->fields()['address'], true);

        try {
            $this->add($zone, $name, $record);
            $ptr && $this->addPointer($zone, $name, $record);
        } finally {
            $this->ad->flush();
        }
    }

    /** @param  array<string, mixed>  $row  the current record, see records() */
    public function updateRecord(string $zoneGuid, array $row, array $data): void
    {
        $zone = $this->primary($zoneGuid);
        $raw = hex2bin($row['raw']);
        $old = DnsRecord::decode($raw);
        $type = $old->typeName();
        if ($old->fields() === null) {
            throw new InvalidArgumentException("Records of type $type cannot be edited.");
        }
        $name = isset($data['name']) && strcasecmp(trim($data['name']), $row['name']) !== 0
            ? self::nodeName($data['name'], $zone)
            : $row['name'];
        $record = $this->build($type, $name, [...$old->fields(), 'ttl' => $old->ttl, 'dynamic' => $old->timestamp > 0, ...$data], $old);
        $ptr = ! empty($data['ptr']) && in_array($type, ['A', 'AAAA']);
        $ptr && $this->reverseZoneFor($record->fields()['address'], true);

        try {
            if ($type === 'SOA') {
                $this->updateSoa($zone, $raw, $record);
            } elseif (strcasecmp($name, $row['name']) === 0) {
                $this->assertFits($name, $record, array_diff_key($this->nodeRecords($zone, $name), [$raw => true]));
                $this->change(self::nodeDn($name, $zone), 'dnsRecord', [$raw], [$record->withSerial($this->nextSerial($zone))->encode()]);
            } else {
                $this->assertDeletable($zone, $row['name'], [$raw]);
                $this->add($zone, $name, $record);
                $this->remove($zone, $row['name'], [$raw], $this->nextSerial($zone));
            }
            if ($ptr) {
                $this->removePointer($zone, $row['name'], $old);
                $this->addPointer($zone, $name, $record);
            }
        } finally {
            $this->ad->flush();
        }
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows  see records()
     * @param  bool  $ptr  delete the pointers of A and AAAA records too
     */
    public function deleteRecords(string $zoneGuid, iterable $rows, bool $ptr = false): void
    {
        $zone = $this->primary($zoneGuid);
        $nodes = [];
        foreach ($rows as $row) {
            $nodes[strtolower($row['name'])][] = hex2bin($row['raw']);
        }
        foreach ($nodes as $name => $raws) {
            $this->assertDeletable($zone, (string) $name, $raws);
        }

        try {
            $serial = $this->nextSerial($zone);
            foreach ($nodes as $name => $raws) {
                $this->remove($zone, (string) $name, $raws, $serial);
                foreach ($ptr ? $raws : [] as $raw) {
                    $this->removePointer($zone, (string) $name, DnsRecord::decode($raw));
                }
            }
        } finally {
            $this->ad->flush();
        }
    }

    private function build(string $type, string $name, array $data, ?DnsRecord $old = null): DnsRecord
    {
        foreach (['target', 'primary'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = self::hostName($data[$field], in_array($type, ['MX', 'SRV']));
            }
        }

        return DnsRecord::make(
            $type,
            $data,
            (int) ($data['ttl'] ?? 3600),
            timestamp: empty($data['dynamic']) ? 0 : ($old?->timestamp ?: DnsRecord::currentHour()),
            rank: $type === 'NS' && $name !== '@' ? DnsRecord::RANK_DELEGATION : DnsRecord::RANK_ZONE,
        );
    }

    private function add(array $zone, string $name, DnsRecord $record): void
    {
        $dn = self::nodeDn($name, $zone);
        $entry = $this->read($dn, ['dnsrecord', 'dnstombstoned']);
        $this->assertFits($name, $record, $this->live($entry ?? []));
        $raw = $record->withSerial($this->nextSerial($zone))->encode();

        if ($entry === null) {
            $this->query()->insert($dn, ['objectclass' => ['top', 'dnsNode'], 'dnsrecord' => [$raw]]);
        } elseif (self::isTombstoned($entry)) {
            $this->change($dn, 'dnsRecord', self::values($entry, 'dnsrecord'), [$raw], tombstoned: false);
        } else {
            $this->change($dn, 'dnsRecord', [], [$raw]);
        }
    }

    /** Remove values of a name. A name without records is marked as deleted: the DNS servers clean it up. */
    private function remove(array $zone, string $name, array $raws, int $serial): void
    {
        $left = array_diff_key($this->nodeRecords($zone, $name), array_flip($raws));
        $left
            ? $this->change(self::nodeDn($name, $zone), 'dnsRecord', $raws, [])
            : $this->change(self::nodeDn($name, $zone), 'dnsRecord', $raws, [DnsRecord::tombstone($serial)->encode()], tombstoned: true);
    }

    /** Names and addresses have to fit to the other records of the name. */
    private function assertFits(string $name, DnsRecord $record, array $others): void
    {
        $type = $record->typeName();
        if ($type === 'CNAME' && $name === '@') {
            throw new InvalidArgumentException('The zone itself cannot be an alias (CNAME).');
        }
        foreach ($others as $other) {
            if ($type === 'CNAME' || $other->typeName() === 'CNAME') {
                throw new InvalidArgumentException("An alias (CNAME) cannot share its name with other records, and \"$name\" already has a {$other->typeName()} record.");
            }
            $same = $type === 'TXT' ? $other->data === $record->data : strcasecmp($other->text(), $record->text()) === 0;
            if ($other->typeName() === $type && $same) {
                throw new InvalidArgumentException('This record already exists.');
            }
        }
    }

    private function assertDeletable(array $zone, string $name, array $raws): void
    {
        if ($name !== '@') {
            return;
        }
        $types = array_map(
            fn (DnsRecord $record) => $record->typeName(),
            array_diff_key($this->nodeRecords($zone, $name), array_flip($raws)),
        );
        if (array_diff(['SOA', 'NS'], $types)) {
            throw new InvalidArgumentException('The SOA record and the last name server of a zone cannot be deleted.');
        }
    }

    // -------------------------------------------------------------- Pointers

    /** The reverse zone an address belongs to. */
    private function reverseZoneFor(string $address, bool $required = false): ?array
    {
        $pointer = self::pointerName($address);
        $zone = collect($this->zones())
            ->filter(fn (array $zone) => $zone['editable'] && str_ends_with($pointer, '.'.strtolower($zone['name'])))
            ->sortByDesc(fn (array $zone) => strlen($zone['name']))
            ->first();
        if ($required && ! $zone) {
            throw new InvalidArgumentException("There is no reverse lookup zone for $address. Create one, or save the record without a PTR record.");
        }

        return $zone;
    }

    private function addPointer(array $zone, string $name, DnsRecord $record): void
    {
        $address = $record->fields()['address'];
        $reverse = $this->reverseZoneFor($address, true);
        $node = self::nodeName(self::pointerName($address).'.', $reverse);
        if (! $this->pointers($reverse, $node, self::fqdn($name, $zone))) {
            $pointer = $this->build('PTR', $node, ['target' => self::fqdn($name, $zone), 'ttl' => $record->ttl]);
            $this->add($reverse, $node, $pointer);
        }
    }

    private function removePointer(array $zone, string $name, DnsRecord $record): void
    {
        if (! in_array($record->typeName(), ['A', 'AAAA']) || ! ($address = $record->fields()['address'] ?? null)) {
            return;
        }
        if ($reverse = $this->reverseZoneFor($address)) {
            $node = self::nodeName(self::pointerName($address).'.', $reverse);
            if ($raws = $this->pointers($reverse, $node, self::fqdn($name, $zone))) {
                $this->remove($reverse, $node, $raws, $this->nextSerial($reverse));
            }
        }
    }

    /** Values of the PTR records of a node that point to a host. */
    private function pointers(array $reverse, string $node, string $host): array
    {
        return array_keys(array_filter(
            $this->nodeRecords($reverse, $node),
            fn (DnsRecord $record) => $record->typeName() === 'PTR' && strcasecmp($record->text(), $host) === 0,
        ));
    }

    // --------------------------------------------------------- Start of authority

    /** Increase the serial number of the zone, so secondary servers notice the change. */
    private function nextSerial(array $zone): int
    {
        for ($attempt = 1; ; $attempt++) {
            [$raw, $soa] = $this->soa($zone);
            $serial = $soa->fields()['serial'] % 0xFFFFFFFF + 1;
            $next = DnsRecord::make('SOA', ['serial' => $serial] + $soa->fields(), $soa->ttl, $serial, $soa->timestamp, $soa->rank);
            try {
                $this->change(self::nodeDn('@', $zone), 'dnsRecord', [$raw], [$next->encode()]);

                return $serial;
            } catch (LdapRecordException $e) {
                // Someone else, for example a dynamic update, was faster.
                if ($attempt === 3 || $e->getDetailedError()?->getErrorCode() !== self::NO_SUCH_ATTRIBUTE) {
                    throw $e;
                }
            }
        }
    }

    private function updateSoa(array $zone, string $raw, DnsRecord $record): void
    {
        // The serial number must not go backwards.
        $fields = $record->fields();
        $serial = max((int) $fields['serial'], DnsRecord::decode($raw)->fields()['serial'] + 1);
        $record = DnsRecord::make('SOA', ['serial' => $serial] + $fields, $record->ttl, $serial, $record->timestamp, $record->rank);
        $this->change(self::nodeDn('@', $zone), 'dnsRecord', [$raw], [$record->encode()]);
    }

    /** @return array{string, DnsRecord} */
    private function soa(array $zone): array
    {
        foreach ($this->nodeRecords($zone, '@') as $raw => $record) {
            if ($record->typeName() === 'SOA' && $record->fields()) {
                return [$raw, $record];
            }
        }
        throw new InvalidArgumentException("The zone \"{$zone['name']}\" has no SOA record.");
    }

    // ----------------------------------------------------------------- Names

    public static function isReverse(string $zone): bool
    {
        return (bool) preg_match('/(^|\.)(in-addr|ip6)\.arpa$/i', $zone);
    }

    /** 192.168.1.5 => 5.1.168.192.in-addr.arpa */
    public static function pointerName(string $address): string
    {
        $bytes = inet_pton($address);

        return strlen($bytes) === 4
            ? implode('.', array_reverse(array_map('ord', str_split($bytes)))).'.in-addr.arpa'
            : implode('.', str_split(strrev(bin2hex($bytes)))).'.ip6.arpa';
    }

    /** The address a full name in a reverse zone stands for. */
    public static function addressOf(string $fqdn): ?string
    {
        if (preg_match('/^((?:\d+\.){4})in-addr\.arpa$/i', $fqdn, $m)) {
            return implode('.', array_reverse(explode('.', rtrim($m[1], '.'))));
        }
        if (preg_match('/^((?:[0-9a-f]\.){32})ip6\.arpa$/i', $fqdn, $m)) {
            return inet_ntop(hex2bin(strrev(str_replace('.', '', $m[1]))));
        }

        return null;
    }

    /** 192.168.1.0/24 => 1.168.192.in-addr.arpa */
    public static function reverseZoneName(string $network): string
    {
        [$address, $prefix] = [...explode('/', trim($network), 2), ''];
        $v4 = (bool) filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        if (! filter_var($address, FILTER_VALIDATE_IP) || ! ctype_digit($prefix)) {
            throw new InvalidArgumentException("\"$network\" is not a network, like 192.168.1.0/24 or 2001:db8::/32.");
        }
        [$step, $max, $labels] = $v4 ? [8, 24, 4] : [4, 124, 32];
        if ($prefix < $step || $prefix > $max || $prefix % $step) {
            throw new InvalidArgumentException($v4
                ? 'The prefix length of an IPv4 reverse zone has to be 8, 16 or 24.'
                : 'The prefix length of an IPv6 reverse zone has to be a multiple of 4.');
        }

        return implode('.', array_slice(explode('.', self::pointerName($address)), $labels - intdiv((int) $prefix, $step)));
    }

    public static function fqdn(string $name, array $zone): string
    {
        return $name === '@' ? $zone['name'] : "$name.{$zone['name']}";
    }

    /** Name of a record relative to its zone. Full names, and addresses in reverse zones, are accepted too. */
    public static function nodeName(?string $name, array $zone): string
    {
        $name = trim((string) $name);
        if ($zone['reverse'] && filter_var($name, FILTER_VALIDATE_IP)) {
            $name = self::pointerName($name).'.';
        }
        $absolute = str_ends_with($name, '.');
        $name = rtrim($name, '.');
        if ($name === '' || $name === '@' || strcasecmp($name, $zone['name']) === 0) {
            return '@';
        }
        if (str_ends_with(strtolower($name), strtolower(".{$zone['name']}"))) {
            $name = substr($name, 0, -strlen($zone['name']) - 1);
        } elseif ($absolute) {
            throw new InvalidArgumentException("\"$name\" does not belong to the zone \"{$zone['name']}\".");
        }
        if (strlen(self::fqdn($name, $zone)) > 253 || ! preg_match('/^(\*|[a-z0-9_\/-]{1,63})(\.[a-z0-9_\/-]{1,63})*$/i', $name)) {
            throw new InvalidArgumentException("\"$name\" is not a valid record name.");
        }

        return $name;
    }

    /** Targets are always full names: without this check "www" would silently point to a top level domain. */
    private static function hostName(string $name, bool $allowRoot): string
    {
        $name = trim($name);
        if ($name === '.' && $allowRoot) {
            return $name;
        }
        if (! str_contains($name, '.') || filter_var($name, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException("\"$name\" is not a full host name, like server.example.com.");
        }

        return rtrim($name, '.');
    }

    private static function nodeDn(string $name, array $zone): string
    {
        return 'DC='.ldap_escape($name, '', LDAP_ESCAPE_DN).','.$zone['dn'];
    }

    // ------------------------------------------------------------- Directory

    /** Scopes new zones can be created in. */
    public function scopeOptions(): array
    {
        return collect($this->containers())->map(fn (string $dn, string $scope) => self::SCOPES[$scope] ?? $scope)->all();
    }

    /** @return array<string, string> scope => DN of the container of its zones */
    private function containers(): array
    {
        return $this->root()['containers'];
    }

    private function domain(): string
    {
        return $this->root()['domain'];
    }

    private function root(): array
    {
        return $this->ad->cached('dns.root', function () {
            $root = $this->read('', ['namingcontexts', 'defaultnamingcontext', 'rootdomainnamingcontext', 'configurationnamingcontext', 'schemanamingcontext', 'dnshostname']);
            $domain = $root['defaultnamingcontext'][0];
            $known = [
                strtolower("DC=DomainDnsZones,$domain") => 'domain',
                strtolower("DC=ForestDnsZones,{$root['rootdomainnamingcontext'][0]}") => 'forest',
            ];
            $skip = [$domain, $root['configurationnamingcontext'][0], $root['schemanamingcontext'][0]];

            $containers = [];
            foreach (array_diff(self::values($root, 'namingcontexts'), $skip) as $context) {
                // Anything else is a partition with its own list of servers, or the domain of a global catalog.
                $containers[$known[strtolower($context)] ?? $context] = "CN=MicrosoftDNS,$context";
            }
            $containers['legacy'] = "CN=MicrosoftDNS,CN=System,$domain";
            $containers = array_filter($containers, fn (string $dn) => $this->read($dn, ['name']) !== null);

            return [
                'domain' => ltrim(preg_replace('/,?DC=/i', '.', $domain), '.'),
                'server' => $root['dnshostname'][0],
                'containers' => $containers,
            ];
        });
    }

    /** Name servers of the domain, which new zones are served by too. */
    private function nameServers(): array
    {
        $servers = [$this->root()['server']];
        if ($zone = collect($this->zones())->first(fn (array $zone) => strcasecmp($zone['name'], $this->domain()) === 0)) {
            foreach ($this->nodeRecords($zone, '@') as $record) {
                $record->typeName() === 'NS' && $servers[] = $record->text();
            }
        }

        return array_values(array_unique(array_map('strtolower', $servers)));
    }

    private function primary(string $guid): array
    {
        $zone = $this->zone($guid);

        return $zone['editable'] ? $zone : throw new InvalidArgumentException('Only primary zones can be edited.');
    }

    /** @return array<string, DnsRecord> the stored value => record */
    private function nodeRecords(array $zone, string $name): array
    {
        return $this->live($this->read(self::nodeDn($name, $zone), ['dnsrecord', 'dnstombstoned']) ?? []);
    }

    /** @return array<string, DnsRecord> */
    private function live(array $entry): array
    {
        $records = [];
        foreach (self::isTombstoned($entry) ? [] : self::values($entry, 'dnsrecord') as $raw) {
            $record = DnsRecord::decode($raw);
            if (! $record->isTombstone()) {
                $records[$raw] = $record;
            }
        }

        return $records;
    }

    private static function isTombstoned(array $entry): bool
    {
        return ($entry['dnstombstoned'][0] ?? null) === 'TRUE';
    }

    private static function values(array $entry, string $attribute): array
    {
        $values = $entry[$attribute] ?? [];
        unset($values['count']);

        return array_values($values);
    }

    /** Only the given values are replaced, so changes the DNS servers make at the same time are not lost. */
    private function change(string $dn, string $attribute, array $remove, array $add, ?bool $tombstoned = null): void
    {
        $modifications = [];
        if ($remove) {
            $modifications[] = ['attrib' => $attribute, 'modtype' => LDAP_MODIFY_BATCH_REMOVE, 'values' => $remove];
        }
        if ($add) {
            $modifications[] = ['attrib' => $attribute, 'modtype' => LDAP_MODIFY_BATCH_ADD, 'values' => $add];
        }
        if ($tombstoned !== null) {
            $modifications[] = ['attrib' => 'dNSTombstoned', 'modtype' => LDAP_MODIFY_BATCH_REPLACE, 'values' => [$tombstoned ? 'TRUE' : 'FALSE']];
        }
        $this->query()->update($dn, $modifications);
    }

    private function search(string $container, string $filter, array $attributes): array
    {
        return $this->query()->setBaseDn($container)->list()->rawFilter($filter)->select($attributes)->paginate();
    }

    /** An object, or null when it does not exist on this server. */
    private function read(string $dn, array $attributes): ?array
    {
        try {
            return $this->query()->setBaseDn($dn)->read()->rawFilter('(objectClass=*)')->select($attributes)->get()[0] ?? null;
        } catch (LdapRecordException $e) {
            if ($e->getDetailedError()?->getErrorCode() === self::REFERRAL) {
                return null;
            }
            throw $e;
        }
    }

    private function query(): Builder
    {
        return Container::getConnection(config('ldap.default'))->query();
    }

    // ------------------------------------------------------- Zone properties

    /** @return array{int, string} id and data */
    private static function decodeProperty(string $raw): array
    {
        $header = unpack('Vlength/Vname/Vflag/Vversion/Vid', str_pad($raw, 20, "\0"));

        return [$header['id'], substr($raw, 20, $header['length'])];
    }

    /** Ends with an unused name of four bytes. Samba ignores the property without all of them. */
    public static function encodeProperty(int $id, string $data): string
    {
        return pack('VVVVV', strlen($data), 0, 0, 1, $id).$data.pack('V', 0);
    }
}
