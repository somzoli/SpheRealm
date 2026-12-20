<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Settings;
use App\Models\SshKeys;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Dns\Dns;
use Throwable;

/**
 * Browser based SSH, RDP and VNC sessions through the Guacamole gateway (gateway/server.js).
 */
class RemoteAccess
{
    /** Client type => protocol and default port. */
    public const PROTOCOLS = [
        'linux' => ['ssh', 22],
        'windows' => ['rdp', 3389],
        'macos' => ['vnc', 5900],
    ];

    /** Seconds to get from the login form to the console. */
    private const TICKET_TTL = 60;

    /** Seconds the browser has to open the connection. */
    private const TOKEN_TTL = 30;

    public static function protocol(Client $client): ?string
    {
        return self::PROTOCOLS[$client->type][0] ?? null;
    }

    public static function port(Client $client): int
    {
        return (int) ($client->port ?: self::PROTOCOLS[$client->type][1] ?? 0);
    }

    /** Current address: domain computers are looked up by name, others use the stored IP. */
    public function address(Client $client): ?string
    {
        return ($client->hostname ? $this->resolve($client->hostname) : null) ?? $client->ip;
    }

    public function resolve(string $hostname): ?string
    {
        $server = Settings::where('option', 'dns_server')->value('value');

        try {
            if (filled($server)) {
                $records = (new Dns)->useNameserver($server)->getRecords($hostname, 'A');

                return isset($records[0]) ? $records[0]->ip() : null;
            }
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $ip = gethostbyname($hostname);

        return $ip === $hostname && ! filter_var($ip, FILTER_VALIDATE_IP) ? null : $ip;
    }

    public function isReachable(string $address, int $port): bool
    {
        $socket = @fsockopen($address, $port, $code, $message, config('remote.connect_timeout'));
        if (! $socket) {
            return false;
        }
        fclose($socket);

        return true;
    }

    /**
     * Keep the login encrypted on the server and return a single use ticket for it,
     * so credentials never appear in a URL or in the session.
     */
    public function issueTicket(User $user, Client $client, array $login, bool $throughAgent = false): string
    {
        // The address of a tunnel is only known by the gateway.
        $address = $throughAgent ? '127.0.0.1' : $this->address($client) ?? throw new RuntimeException('The address of the computer is unknown.');
        $ticket = Str::random(48);

        Cache::put("remote.$ticket", Crypt::encrypt([
            'user' => $user->getKey(),
            'client' => $client->getKey(),
            'name' => $client->name,
            'agent' => $throughAgent ? ['agent' => $client->agent->id, 'user' => Agents::displayName($user), 'port' => self::port($client)] : null,
            'connection' => [
                'type' => self::protocol($client),
                'settings' => $this->settings($client, $address, $login),
            ],
        ]), self::TICKET_TTL);

        return $ticket;
    }

    public function redeemTicket(User $user, string $ticket): ?array
    {
        $payload = Cache::pull("remote.$ticket");
        $session = $payload ? Crypt::decrypt($payload) : null;

        return $session && $session['user'] === $user->getKey() ? $session : null;
    }

    /**
     * Query string that lets the browser open exactly one gateway connection. With an agent the
     * connection goes through it, instead of the network.
     *
     * @param  array{agent: string, user: string, port: int} | null  $agent
     */
    public function gatewayQuery(array $connection, ?array $agent = null): string
    {
        $key = $this->key();
        $iv = random_bytes(16);
        $content = ['connection' => $connection, ...($agent ? ['agent' => ['id' => Str::uuid()->toString(), ...$agent]] : [])];
        $cipher = openssl_encrypt(json_encode($content), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        $token = base64_encode(json_encode(['iv' => base64_encode($iv), 'value' => base64_encode($cipher)]));

        return $this->sign($token);
    }

    /** Query string for another door of the gateway. The content can be read, but not changed. */
    public function signedQuery(string $purpose, array $content): string
    {
        // Every query is different, because the gateway takes each only once.
        return $this->sign(base64_encode(json_encode([...$content, 'nonce' => Str::random(16)])), "$purpose.");
    }

    private function sign(string $token, string $purpose = ''): string
    {
        $expires = time() + self::TOKEN_TTL;

        return http_build_query([
            'token' => $token,
            'expires' => $expires,
            'signature' => hash_hmac('sha256', "$purpose$expires.$token", $this->key()),
        ]);
    }

    public function isConfigured(): bool
    {
        return (bool) preg_match('/^[0-9a-f]{64}$/i', (string) config('remote.key'));
    }

    private function key(): string
    {
        return $this->isConfigured()
            ? hex2bin(config('remote.key'))
            : throw new RuntimeException('The gateway key has to be 64 hexadecimal characters.');
    }

    private function settings(Client $client, string $address, array $login): array
    {
        $settings = [
            'hostname' => $address,
            'port' => (string) self::port($client),
            'username' => $login['username'] ?? '',
        ];

        if (self::protocol($client) === 'ssh' && ($login['method'] ?? null) === 'key') {
            $key = SshKeys::findOrFail($login['ssh_key']);

            return array_filter([
                ...$settings,
                'private-key' => trim(str_replace("\r\n", "\n", $key->private))."\n",
                'passphrase' => $login['passphrase'] ?? null,
            ]);
        }

        $settings['password'] = $login['password'] ?? '';

        return array_filter(match (self::protocol($client)) {
            'rdp' => [
                ...$settings,
                'domain' => $login['domain'] ?? null,
                'security' => 'any',
                'ignore-cert' => config('remote.rdp_ignore_certificate') ? 'true' : null,
                'server-layout' => config('remote.rdp_keyboard'),
                'resize-method' => 'display-update',
                'enable-font-smoothing' => 'true',
            ],
            'vnc' => [
                ...$settings,
                // guacd 1.6.0 crashes when the browser sends its size before the VNC login is finished.
                // The page scales the picture, so resizing the display of the computer is not needed.
                'disable-display-resize' => 'true',
            ],
            default => $settings,
        });
    }
}
