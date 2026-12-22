<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AgentData;
use App\Models\AgentEnrollment;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The agents of the computers: enrolling, recognizing them, and asking the gateway about them.
 *
 * An agent gets a secret when it is enrolled. After that it signs a JWT for every request, which
 * is valid for a minute and only once. The connection to the gateway is opened with a query that
 * the panel signs, like every other connection of the gateway.
 */
class Agents
{
    /** Seconds a JWT may be valid, and the clocks may differ. */
    private const MAX_AGE = 120;

    private const LEEWAY = 30;

    /** Operations whose last answer is kept for the time when the agent is not connected. */
    public const KEPT = ['system.info', 'app.list'];

    public function __construct(private RemoteAccess $remote, private AgentPackages $packages) {}

    // ---------------------------------------------------------------- Enrollment

    /** Token for an installer. It is only shown here. */
    public function createEnrollment(?Client $client, int $uses, int $days): string
    {
        AgentEnrollment::where('expires_at', '<', now())->delete();
        $token = Str::random(48);
        AgentEnrollment::create([
            'token' => hash('sha256', $token),
            'client_id' => $client?->getKey(),
            'uses' => $client ? 1 : $uses,
            'expires_at' => now()->addDays($days),
        ]);

        return $token;
    }

    /** @param  array{token: string, hostname: string, os: string, target: string}  $computer */
    public function enroll(array $computer, ?string $ip): Agent
    {
        return DB::transaction(function () use ($computer, $ip) {
            $enrollment = AgentEnrollment::where('token', hash('sha256', $computer['token']))
                ->where('expires_at', '>', now())->where('uses', '>', 0)->lockForUpdate()->first()
                ?? throw new RuntimeException('This installer has expired, download a new one from the panel.');

            $client = $enrollment->client ?? $this->findClient($computer['hostname'], $computer['target'] === AgentPackages::ANDROID);
            if ($client?->agent && ! $enrollment->client_id) {
                // Anybody can call a computer by this name, so it does not replace the agent.
                throw new RuntimeException("$client->name has an agent already. Remove it in the panel first, or download the installer for this computer.");
            }
            $taken = Client::where('name', $computer['hostname'])->exists();
            $client ??= Client::create([
                'name' => $computer['hostname'].($taken ? '-'.Str::lower(Str::random(4)) : ''),
                'hostname' => $computer['hostname'],
                'ip' => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null,
                'type' => Str::before($computer['target'], '-'),
            ]);

            $enrollment->decrement('uses');
            if ($client->agent) {
                $this->remove($client->agent);
            }

            return $client->agent()->create([
                'secret' => Str::random(64),
                ...Arr::only($computer, ['hostname', 'os', 'target']),
            ]);
        });
    }

    private function findClient(string $hostname, bool $mobile): ?Client
    {
        $hostname = Str::lower($hostname);
        $short = Str::before($hostname, '.');
        // A phone chooses its own name, so it must not take the place of a computer, or the other way round.
        $candidates = Client::with('agent')->where('type', $mobile ? '=' : '!=', 'android')->get();
        $matches = $candidates->filter(function (Client $client) use ($hostname, $short) {
            $names = array_map(Str::lower(...), array_filter([$client->hostname, $client->name]));

            // A full name has to be the same. A short one stands for every domain.
            return in_array($hostname, $names) || in_array($short, $names)
                || ($hostname === $short && in_array($short, array_map(fn ($name) => Str::before($name, '.'), $names)));
        });

        return $matches->count() === 1 ? $matches->first() : $matches->first(fn (Client $client) => Str::lower($client->hostname ?? '') === $hostname);
    }

    public function remove(Agent $agent): void
    {
        $agent->delete();
        $this->tell('disconnect', $agent);
        Cache::forget('agents.online');
    }

    // ------------------------------------------------------------- Authentication

    /** The agent that signed the JWT, or null. */
    public function authenticate(?string $token): ?Agent
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$head, $claims, $signature] = array_map(fn (string $part) => base64_decode(strtr($part, '-_', '+/'), true), $parts);
        $head = json_decode($head ?: '', true);
        $claims = json_decode($claims ?: '', true);
        // The algorithm is not chosen by the token.
        if (! is_array($head) || ! is_array($claims) || ($head['alg'] ?? null) !== 'HS256' || ! Str::isUuid($head['kid'] ?? null)) {
            return null;
        }
        $agent = Agent::find($head['kid']);
        if (! $agent || ! hash_equals(hash_hmac('sha256', "$parts[0].$parts[1]", $agent->secret, true), (string) $signature)) {
            return null;
        }

        $issued = $claims['iat'] ?? null;
        $expires = $claims['exp'] ?? null;
        $id = $claims['jti'] ?? null;
        $valid = ($claims['aud'] ?? null) === 'spherealm' && is_int($issued) && is_int($expires) && is_string($id) && $id !== ''
            && $issued <= time() + self::LEEWAY && $expires >= time() - self::LEEWAY && $expires - $issued <= self::MAX_AGE;

        // Once: the id is kept until the token would have expired anyway.
        return $valid && Cache::add('agents.jwt.'.hash('sha256', "$agent->id.$id"), true, self::MAX_AGE + 2 * self::LEEWAY) ? $agent : null;
    }

    // ------------------------------------------------------------------- Addresses

    /** Address of the panel for agents. */
    public static function url(): string
    {
        return rtrim(config('agent.url') ?: request()->getSchemeAndHttpHost(), '/');
    }

    /** Agents refuse an address without encryption, except on their own computer. */
    public static function isSecure(string $url): bool
    {
        return str_starts_with($url, 'https://') || in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', 'localhost', '[::1]'], true);
    }

    /** Address that lets the agent open one connection to the gateway. */
    public function gatewayUrl(Agent $agent): string
    {
        $base = config('remote.url') ?: preg_replace('/^http/', 'ws', self::url()).'/remote-gateway';

        return rtrim($base, '/').'/agent?'.$this->remote->signedQuery('agent', ['agent' => $agent->id, 'name' => $agent->client->name]);
    }

    /** Query that lets the browser of the user manage the computer. */
    public function sessionQuery(Agent $agent, User $user): string
    {
        return $this->remote->signedQuery('session', ['agent' => $agent->id, 'user' => self::displayName($user)]);
    }

    /** The name the user of the computer sees. */
    public static function displayName(User $user): string
    {
        return $user->realname ?: $user->name;
    }

    /** Page a phone opens to get the app and to enroll. The token stays in the browser of the phone. */
    public static function appUrl(string $token): string
    {
        return self::url()."/agent-app#$token";
    }

    // --------------------------------------------------------------------- Gateway

    /** @return array<string, int> id of the connected agents => time of the connection */
    public function online(): array
    {
        return Cache::remember('agents.online', 5, fn () => $this->ask('online') ?? []);
    }

    public function isOnline(?Agent $agent): bool
    {
        return $agent && isset($this->online()[$agent->id]);
    }

    /** @param  'check' | 'disconnect'  $action */
    public function tell(string $action, Agent $agent): bool
    {
        return (bool) ($this->ask($action, $agent)['done'] ?? false);
    }

    private function ask(string $action, ?Agent $agent = null): ?array
    {
        if (! $this->remote->isConfigured()) {
            return null;
        }
        $host = config('remote.gateway_host');
        $host = $host === '0.0.0.0' ? '127.0.0.1' : $host;
        try {
            return Http::connectTimeout(1)->timeout(3)
                ->get("http://$host:".config('remote.gateway_port').'/api?'.$this->remote->signedQuery('api', ['action' => $action, 'agent' => $agent?->id]))
                ->throw()->json();
        } catch (Throwable) {
            return null; // not running: the other ways of connecting still work
        }
    }

    // ------------------------------------------------------------- Last known data

    /** Keep an answer of the agent in the place of the previous one. */
    public function keep(Agent $agent, string $name, array $data): void
    {
        $agent->data()->updateOrCreate(['name' => $name], ['data' => $data, 'known_at' => now()]);
        $agent->update(['seen_at' => now()]);
    }

    /** @return array<string, array{data: array, at: int}> name of the operation => its last answer, and when it was given (ms) */
    public function lastKnown(Agent $agent): array
    {
        return $agent->data()->get()->mapWithKeys(fn (AgentData $known) => [
            $known->name => ['data' => $known->data, 'at' => $known->known_at->getTimestampMs()],
        ])->all();
    }

    // --------------------------------------------------------------------- Updates

    public function isCurrent(Agent $agent): bool
    {
        if ($agent->isMobile()) {
            return $agent->version === $this->packages->android()['version'];
        }

        return $agent->version === $this->packages->agent()['version']
            && $agent->python === ($this->packages->python($agent->target)['version'] ?? $agent->python);
    }

    /** What the agent should run, if it does not yet. */
    public function offer(Agent $agent): ?array
    {
        $python = $this->packages->python($agent->target);
        if (! $python || $this->isCurrent($agent) || ! (config('agent.update_clients') || $agent->update_requested)) {
            return null;
        }
        $program = $this->packages->agent();

        return [
            'now' => $agent->update_requested,
            'agent' => ['version' => $program['version'], 'sha256' => $program['sha256'], 'path' => 'files/agent'],
            'python' => ['version' => $python['version'], 'sha256' => $python['sha256'], 'path' => 'files/python'],
        ];
    }

    /** Update without waiting for the next check. */
    public function requestUpdate(Agent $agent): bool
    {
        $agent->update(['update_requested' => true, 'problem' => null]);

        return $this->tell('check', $agent);
    }
}
