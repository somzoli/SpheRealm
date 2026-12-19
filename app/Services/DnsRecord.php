<?php

namespace App\Services;

use Carbon\Carbon;
use InvalidArgumentException;

/**
 * One value of the dnsRecord attribute, as DNS servers store it in Active Directory ([MS-DNSP] 2.3.2.2).
 *
 * The header is little endian except for the TTL, the numbers in the record data are big endian.
 */
final class DnsRecord
{
    public const TYPES = [
        'A' => 1, 'NS' => 2, 'CNAME' => 5, 'SOA' => 6, 'PTR' => 12, 'MX' => 15, 'TXT' => 16, 'AAAA' => 28, 'SRV' => 33,
    ];

    /** Names of types that can be listed and deleted only. */
    private const OTHER_TYPES = [
        13 => 'HINFO', 17 => 'RP', 18 => 'AFSDB', 24 => 'SIG', 25 => 'KEY', 29 => 'LOC', 35 => 'NAPTR', 39 => 'DNAME',
        43 => 'DS', 46 => 'RRSIG', 47 => 'NSEC', 48 => 'DNSKEY', 49 => 'DHCID', 50 => 'NSEC3', 51 => 'NSEC3PARAM',
        52 => 'TLSA', 65281 => 'WINS', 65282 => 'WINSR',
    ];

    private const TOMBSTONE = 0;

    private const VERSION = 5;

    /** Data of the zone itself, and name servers of a delegated zone. */
    public const RANK_ZONE = 0xF0;

    public const RANK_DELEGATION = 0x82;

    /** Hours between 1601-01-01 and 1970-01-01. */
    private const EPOCH_HOURS = 3234576;

    private function __construct(
        public readonly int $type,
        public readonly string $data,
        public readonly int $ttl,
        public readonly int $serial,
        /** Hours since 1601, 0 for static records. */
        public readonly int $timestamp,
        public readonly int $rank = self::RANK_ZONE,
    ) {}

    // -------------------------------------------------------------- Binary form

    public static function decode(string $raw): self
    {
        if (strlen($raw) < 24) {
            throw new InvalidArgumentException('The DNS record is damaged.');
        }
        $header = unpack('vlength/vtype/Cversion/Crank/vflags/Vserial/Nttl/Vreserved/Vtimestamp', $raw);

        return new self($header['type'], substr($raw, 24, $header['length']), $header['ttl'], $header['serial'], $header['timestamp'], $header['rank']);
    }

    public function encode(): string
    {
        return pack('vvCCvVNVV', strlen($this->data), $this->type, self::VERSION, $this->rank, 0, $this->serial, $this->ttl, 0, $this->timestamp).$this->data;
    }

    /** The only value of a deleted name, kept until the servers have noticed the deletion. */
    public static function tombstone(int $serial): self
    {
        $fileTime = (time() + self::EPOCH_HOURS * 3600) * 10_000_000;

        return new self(self::TOMBSTONE, pack('P', $fileTime), 0, $serial, 0, 0);
    }

    /**
     * Build a record from form fields.
     *
     * @param  array<string, mixed>  $fields  see fields()
     */
    public static function make(string $type, array $fields, int $ttl = 3600, int $serial = 1, int $timestamp = 0, int $rank = self::RANK_ZONE): self
    {
        $data = match ($type) {
            'A' => self::packAddress($fields['address'], FILTER_FLAG_IPV4),
            'AAAA' => self::packAddress($fields['address'], FILTER_FLAG_IPV6),
            'CNAME', 'NS', 'PTR' => self::packName($fields['target']),
            'MX' => pack('n', self::number($fields['preference'])).self::packName($fields['target'], true),
            'SRV' => pack('nnn', self::number($fields['priority']), self::number($fields['weight']), self::number($fields['port']))
                .self::packName($fields['target'], true),
            'TXT' => self::packText((string) ($fields['text'] ?? '')),
            'SOA' => pack(
                'NNNNN',
                self::number($fields['serial'], 0xFFFFFFFF),
                self::number($fields['refresh'], 0x7FFFFFFF),
                self::number($fields['retry'], 0x7FFFFFFF),
                self::number($fields['expire'], 0x7FFFFFFF),
                self::number($fields['minimum'], 0x7FFFFFFF),
            ).self::packName($fields['primary']).self::packName(self::mailboxToName($fields['responsible'])),
            default => throw new InvalidArgumentException("Records of type $type cannot be edited."),
        };
        if (strlen($data) > 0xFFFF) {
            throw new InvalidArgumentException('The record is too long.');
        }

        return new self(self::TYPES[$type], $data, self::number($ttl, 0x7FFFFFFF), $serial, $timestamp, $rank);
    }

    public function withSerial(int $serial): self
    {
        return new self($this->type, $this->data, $this->ttl, $serial, $this->timestamp, $this->rank);
    }

    // ------------------------------------------------------------ Readable form

    public function typeName(): string
    {
        return array_search($this->type, self::TYPES, true) ?: self::OTHER_TYPES[$this->type] ?? 'TYPE'.$this->type;
    }

    public function isTombstone(): bool
    {
        return $this->type === self::TOMBSTONE;
    }

    /** Form fields of the record data, or null when the type is unknown or the data cannot be shown without loss. */
    public function fields(): ?array
    {
        try {
            return $this->parse();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** The record data on one line. */
    public function text(): string
    {
        $fields = $this->fields();

        return match (true) {
            $fields === null => '\# '.strlen($this->data).' '.bin2hex($this->data),
            $this->typeName() === 'SOA' => "{$fields['primary']} {$fields['responsible']} ({$fields['serial']})",
            $this->typeName() === 'TXT' => str_replace("\n", ' ', $fields['text']),
            default => implode(' ', $fields),
        };
    }

    private function parse(): ?array
    {
        $type = $this->typeName();
        $minimum = ['A' => 4, 'AAAA' => 16, 'MX' => 3, 'SRV' => 7, 'SOA' => 22][$type] ?? 0;
        if (strlen($this->data) < $minimum) {
            throw new InvalidArgumentException('The DNS record is damaged.');
        }

        switch ($type) {
            case 'A':
            case 'AAAA':
                return ['address' => inet_ntop(substr($this->data, 0, $minimum))];
            case 'CNAME':
            case 'NS':
            case 'PTR':
                return ['target' => self::unpackName($this->data)[0]];
            case 'MX':
                return ['preference' => unpack('n', $this->data)[1], 'target' => self::unpackName($this->data, 2)[0]];
            case 'SRV':
                return [...unpack('npriority/nweight/nport', $this->data), 'target' => self::unpackName($this->data, 6)[0]];
            case 'TXT':
                return ['text' => self::unpackText($this->data)];
            case 'SOA':
                [$primary, $next] = self::unpackName($this->data, 20);

                return [
                    'primary' => $primary,
                    'responsible' => self::unpackName($this->data, $next)[0],
                    ...unpack('Nserial/Nrefresh/Nretry/Nexpire/Nminimum', $this->data),
                ];
            default:
                return null;
        }
    }

    /** When the record was last refreshed, null for static records. */
    public function refreshedAt(): ?Carbon
    {
        return $this->timestamp ? Carbon::createFromTimestampUTC(($this->timestamp - self::EPOCH_HOURS) * 3600) : null;
    }

    public static function currentHour(): int
    {
        return intdiv(now()->getTimestamp(), 3600) + self::EPOCH_HOURS;
    }

    // ----------------------------------------------------------------- Encoding

    private static function number(mixed $value, int $max = 0xFFFF): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]) === false) {
            throw new InvalidArgumentException("\"$value\" is not a number between 0 and $max.");
        }

        return (int) $value;
    }

    private static function packAddress(mixed $address, int $family): string
    {
        $address = trim((string) $address);
        if (! filter_var($address, FILTER_VALIDATE_IP, $family)) {
            throw new InvalidArgumentException("\"$address\" is not a valid ".($family === FILTER_FLAG_IPV4 ? 'IPv4' : 'IPv6').' address.');
        }

        return inet_pton($address);
    }

    /** Length, number of labels, then the labels with their length and a closing zero. */
    private static function packName(mixed $name, bool $allowRoot = false): string
    {
        $name = trim((string) $name);
        if ($name === '.' && $allowRoot) {
            return "\x01\x00\x00";
        }
        // A dot that belongs to a label is escaped.
        $labels = preg_split('/(?<!\\\\)\./', preg_replace('/(?<!\\\\)\.$/', '', $name));
        $packed = '';
        foreach ($labels as $label) {
            $label = stripslashes($label);
            if ($label === '' || strlen($label) > 63 || preg_match('/[\x00-\x20\x7F]/', $label)) {
                throw new InvalidArgumentException("\"$name\" is not a valid host name.");
            }
            $packed .= chr(strlen($label)).$label;
        }
        $packed .= "\0";
        if (strlen($packed) > 255) {
            throw new InvalidArgumentException("\"$name\" is too long.");
        }

        return chr(strlen($packed)).chr(count($labels)).$packed;
    }

    /** @return array{string, int} the name and the position after it */
    private static function unpackName(string $data, int $offset = 0): array
    {
        $length = ord($data[$offset] ?? "\0");
        $end = $offset + 2 + $length;
        $labels = [];
        for ($i = $offset + 2; $i < $end && ($size = ord($data[$i] ?? "\0")) > 0; $i += $size + 1) {
            if ($i + $size >= $end || $end > strlen($data)) {
                throw new InvalidArgumentException('The DNS record is damaged.');
            }
            $labels[] = addcslashes(substr($data, $i + 1, $size), '.\\');
        }
        $name = implode('.', $labels);
        if (! mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException('The DNS record contains binary data.');
        }

        return [$name === '' ? '.' : $name, $end];
    }

    /** Every line is a character string. Longer ones than 255 bytes are split, as resolvers join them again. */
    private static function packText(string $text): string
    {
        $packed = '';
        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            do {
                $part = mb_strcut($line, 0, 255, 'UTF-8');
                $packed .= chr(strlen($part)).$part;
                $line = substr($line, strlen($part));
            } while ($line !== '');
        }

        return $packed;
    }

    private static function unpackText(string $data): string
    {
        $lines = [];
        for ($i = 0; $i < strlen($data); $i += $size + 1) {
            $size = ord($data[$i]);
            $lines[] = substr($data, $i + 1, $size);
        }
        $text = implode("\n", $lines);
        if (! mb_check_encoding($text, 'UTF-8') || substr_count($text, "\n") >= max(1, count($lines))) {
            throw new InvalidArgumentException('The DNS record contains binary data.');
        }

        return $text;
    }

    /** admin.dns@example.com => admin\.dns.example.com */
    private static function mailboxToName(mixed $mailbox): string
    {
        [$local, $domain] = [...explode('@', (string) $mailbox, 2), null];

        return $domain === null ? (string) $mailbox : addcslashes($local, '.\\').'.'.$domain;
    }
}
