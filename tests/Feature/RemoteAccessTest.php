<?php

namespace Tests\Feature;

use App\Controller;
use App\Models\Client;
use App\Models\User;
use App\Services\RemoteAccess;
use Tests\TestCase;

class RemoteAccessTest extends TestCase
{
    private RemoteAccess $remote;

    protected function setUp(): void
    {
        parent::setUp();
        config(['remote.key' => str_repeat('ab', 32)]);
        $this->remote = new RemoteAccess;
    }

    private function user(int $id): User
    {
        return (new User)->forceFill(['id' => $id]);
    }

    private function ticket(string $type, array $login): string
    {
        $client = new Client(['name' => 'PC', 'ip' => '192.0.2.1', 'type' => $type]);

        return $this->remote->issueTicket($this->user(1), $client, $login);
    }

    public function test_ticket_works_once_and_only_for_its_user(): void
    {
        $ticket = $this->ticket('windows', ['username' => 'éva', 'password' => 'titok', 'domain' => 'lab.test']);
        $session = $this->remote->redeemTicket($this->user(1), $ticket);
        $this->assertSame('rdp', $session['connection']['type']);
        $settings = $session['connection']['settings'];
        $this->assertSame(['192.0.2.1', '3389', 'éva', 'titok', 'lab.test'], [
            $settings['hostname'], $settings['port'], $settings['username'], $settings['password'], $settings['domain'],
        ]);
        $this->assertNull($this->remote->redeemTicket($this->user(1), $ticket));

        $this->assertNull($this->remote->redeemTicket($this->user(2), $this->ticket('linux', ['username' => 'a', 'password' => 'b'])));
    }

    public function test_vnc_does_not_resize_the_display(): void
    {
        // Otherwise guacd crashes if the size of the browser arrives during the login.
        $session = $this->remote->redeemTicket($this->user(1), $this->ticket('macos', ['username' => 'a', 'password' => 'b']));
        $this->assertSame('vnc', $session['connection']['type']);
        $this->assertSame('true', $session['connection']['settings']['disable-display-resize']);

        $session = $this->remote->redeemTicket($this->user(1), $this->ticket('linux', ['username' => 'a', 'password' => 'b']));
        $this->assertArrayNotHasKey('disable-display-resize', $session['connection']['settings']);
    }

    public function test_gateway_query_is_signed_and_hides_the_login(): void
    {
        $query = $this->remote->gatewayQuery(['type' => 'ssh', 'settings' => ['password' => 'titok']]);
        parse_str($query, $parts);
        $key = hex2bin(config('remote.key'));

        $this->assertSame(hash_hmac('sha256', $parts['expires'].'.'.$parts['token'], $key), $parts['signature']);
        $this->assertStringNotContainsString('titok', base64_decode($parts['token']));

        $token = json_decode(base64_decode($parts['token']), true);
        $plain = openssl_decrypt(base64_decode($token['value']), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, base64_decode($token['iv']));
        $this->assertSame('titok', json_decode($plain, true)['connection']['settings']['password']);
    }

    public function test_client_type_comes_from_the_operating_system(): void
    {
        $types = ['Windows Server 2022' => 'windows', 'macOS' => 'macos', 'Mac OS X' => 'macos', 'pc-linux-gnu' => 'linux', 'Ubuntu' => 'linux', 'Samba' => 'linux', 'Plan 9' => null];
        foreach ($types as $os => $type) {
            $this->assertSame($type, Controller::clientType($os), $os);
        }
    }
}
