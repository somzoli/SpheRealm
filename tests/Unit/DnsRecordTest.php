<?php

namespace Tests\Unit;

use App\Services\DnsRecord;
use App\Services\DnsZones;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DnsRecordTest extends TestCase
{
    /** Values written by the DNS server of a domain controller. */
    public static function stored(): array
    {
        return [
            'A' => ['0400010005f00000010000000000038400000000000000000a580003', 'A', '10.88.0.3', 900],
            'NS' => ['1000020005f00000010000000000038400000000000000000e0303646331036c6162047465737400', 'NS', 'dc1.lab.test', 900],
            'SRV' => ['1600210005f0000001000000000003840000000000000000000000640cc40e0303646331036c6162047465737400', 'SRV', '0 100 3268 dc1.lab.test', 900],
            'SOA' => ['3b00060005f000000c00000000000e1000000000000000000000000c00000384000002580001518000000e100e0303646331036c616204746573740015030a686f73746d6173746572036c6162047465737400', 'SOA', 'dc1.lab.test hostmaster.lab.test (12)', 3600],
        ];
    }

    #[DataProvider('stored')]
    public function test_stored_records_are_read_and_written_unchanged(string $hex, string $type, string $text, int $ttl): void
    {
        $record = DnsRecord::decode(hex2bin($hex));
        $this->assertSame([$type, $text, $ttl, null], [$record->typeName(), $record->text(), $record->ttl, $record->refreshedAt()]);
        $this->assertSame($hex, bin2hex($record->encode()));
        $this->assertSame($hex, bin2hex(DnsRecord::make($type, $record->fields(), $ttl, $record->serial)->encode()));
    }

    public static function fields(): array
    {
        return [
            ['AAAA', ['address' => '2001:db8::1']],
            ['CNAME', ['target' => 'a.example.com']],
            ['PTR', ['target' => 'a.example.com']],
            ['MX', ['preference' => 10, 'target' => 'mail.example.com']],
            ['MX', ['preference' => 0, 'target' => '.']],
            ['TXT', ['text' => "v=spf1 -all\n\nárvíztűrő"]],
            ['TXT', ['text' => '']],
        ];
    }

    #[DataProvider('fields')]
    public function test_fields_survive_a_round_trip(string $type, array $fields): void
    {
        $this->assertSame($fields, DnsRecord::decode(DnsRecord::make($type, $fields)->encode())->fields());
    }

    public function test_long_text_is_split_without_breaking_characters(): void
    {
        $text = str_repeat('é', 300);
        $stored = DnsRecord::make('TXT', ['text' => $text])->fields()['text'];
        $this->assertSame($text, str_replace("\n", '', $stored));
        $this->assertLessThanOrEqual(255, max(array_map('strlen', explode("\n", $stored))));
    }

    public function test_mail_address_of_the_responsible_person(): void
    {
        $soa = DnsRecord::make('SOA', [
            'primary' => 'dc.example.com', 'responsible' => 'dns.admin@example.com',
            'serial' => 4294967295, 'refresh' => 1, 'retry' => 2, 'expire' => 3, 'minimum' => 4,
        ]);
        $this->assertSame('dns\.admin.example.com', $soa->fields()['responsible']);
        $this->assertSame($soa->encode(), DnsRecord::make('SOA', $soa->fields())->encode());
    }

    public function test_unknown_and_damaged_records_are_shown_as_hexadecimal(): void
    {
        $header = fn (int $type, string $data) => pack('vvCCvVNVV', strlen($data), $type, 5, 240, 0, 1, 60, 0, 0).$data;

        $unknown = DnsRecord::decode($header(999, "\x01\xff"));
        $this->assertSame(['TYPE999', '\# 2 01ff', null], [$unknown->typeName(), $unknown->text(), $unknown->fields()]);
        foreach ([[1, "\x01"], [5, "\x09\x01\x07abc"], [16, "\x02\xff\xfe"], [33, '']] as [$type, $data]) {
            $this->assertNull(DnsRecord::decode($header($type, $data))->fields());
        }
    }

    public static function invalid(): array
    {
        return [
            ['A', ['address' => '2001:db8::1']],
            ['A', ['address' => '10.0.0.256']],
            ['AAAA', ['address' => '10.0.0.1']],
            ['CNAME', ['target' => 'a..b']],
            ['CNAME', ['target' => '.']],
            ['CNAME', ['target' => str_repeat('a', 64).'.com']],
            ['NS', ['target' => str_repeat('abcdefg.', 40).'com']],
            ['MX', ['preference' => 70000, 'target' => 'a.b']],
        ];
    }

    #[DataProvider('invalid')]
    public function test_invalid_data_is_refused(string $type, array $fields): void
    {
        $this->expectException(InvalidArgumentException::class);
        DnsRecord::make($type, $fields);
    }

    public function test_zone_properties_are_written_like_the_servers_do(): void
    {
        $this->assertSame('01000000000000000000000001000000020000000200000000', bin2hex(DnsZones::encodeProperty(0x02, "\x02")));
        $this->assertSame('0400000000000000000000000100000010000000a800000000000000', bin2hex(DnsZones::encodeProperty(0x10, pack('V', 168))));
    }

    public function test_reverse_names(): void
    {
        $this->assertSame('1.168.192.in-addr.arpa', DnsZones::reverseZoneName('192.168.1.0/24'));
        $this->assertSame('10.in-addr.arpa', DnsZones::reverseZoneName('10.0.0.0/8'));
        $this->assertSame('8.b.d.0.1.0.0.2.ip6.arpa', DnsZones::reverseZoneName('2001:db8::/32'));
        foreach (['192.168.1.5', '2001:db8::5'] as $address) {
            $this->assertSame($address, DnsZones::addressOf(DnsZones::pointerName($address)));
        }
        $this->expectException(InvalidArgumentException::class);
        DnsZones::reverseZoneName('192.168.1.0/25');
    }

    public function test_names_are_relative_to_the_zone(): void
    {
        $zone = ['name' => 'example.com', 'reverse' => false];
        $names = ['' => '@', '@' => '@', 'example.com' => '@', 'www' => 'www', 'www.example.com' => 'www', 'a.b.example.com.' => 'a.b', '*' => '*', '_sip._tcp' => '_sip._tcp'];
        foreach ($names as $input => $name) {
            $this->assertSame($name, DnsZones::nodeName($input, $zone), $input);
        }
        $this->assertSame('5', DnsZones::nodeName('192.168.1.5', ['name' => '1.168.192.in-addr.arpa', 'reverse' => true]));

        foreach (['a b', 'a.*', 'www.other.com.', str_repeat('a', 64)] as $input) {
            try {
                DnsZones::nodeName($input, $zone);
                $this->fail("$input was accepted.");
            } catch (InvalidArgumentException) {
            }
        }
    }
}
