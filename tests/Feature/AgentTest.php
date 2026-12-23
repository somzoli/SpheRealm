<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings as SettingsPage;
use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Filament\Resources\ClientResource;
use App\Filament\Resources\ClientResource\Pages\ManageAgent;
use App\Filament\Resources\ClientResource\Pages\ViewClient;
use App\Models\Agent;
use App\Models\Client;
use App\Models\User;
use App\Services\AgentPackages;
use App\Services\Agents;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PharData;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/** Uses a database in memory, a temporary folder for the packages, and no network. */
class AgentTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/agents-'.uniqid();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.env' => 'local', // Filament refuses users that do not implement FilamentUser elsewhere
            'remote.key' => str_repeat('ab', 32),
            'remote.url' => null,
            'agent.url' => 'https://panel.lab.test',
            'agent.storage' => $this->storage,
            'agent.python' => '3.14',
            'agent.update_clients' => true,
        ]);
        $this->artisan('migrate');
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function signIn(string ...$permissions): User
    {
        $user = User::create(['name' => uniqid('u'), 'realname' => 'Teszt Elek', 'email' => uniqid().'@lab.test', 'password' => 'x']);
        $user->givePermissionTo(array_map(fn ($name) => Permission::findOrCreate($name, 'web'), $permissions));
        $this->actingAs($user, 'web');

        return $user;
    }

    private function enroll(string $hostname, ?Client $for = null, int $uses = 1)
    {
        return $this->postJson('/api/agent/enroll', [
            'token' => app(Agents::class)->createEnrollment($for, $uses, 1),
            'hostname' => $hostname, 'os' => 'Windows 11', 'target' => 'windows-x86_64',
        ]);
    }

    private function agent(string $name = 'PC1'): Agent
    {
        return Client::create(['name' => $name, 'hostname' => "$name.lab.test", 'type' => 'windows', 'ip' => '192.0.2.1'])
            ->agent()->create(['secret' => 'secret', 'target' => 'windows-x86_64', 'hostname' => $name, 'version' => 'old', 'python' => 'old']);
    }

    private function token(Agent $agent, array $claims = [], string $secret = 'secret', array $head = []): string
    {
        $encode = fn (string $data) => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $body = $encode(json_encode(['alg' => 'HS256', 'kid' => $agent->id, ...$head])).'.'
            .$encode(json_encode(['aud' => 'spherealm', 'iat' => time(), 'exp' => time() + 60, 'jti' => uniqid('', true), ...$claims]));

        return "$body.".$encode(hash_hmac('sha256', $body, $secret, true));
    }

    private function checkIn(string $token)
    {
        return $this->withToken($token)->postJson('/api/agent/check-in', ['hostname' => 'PC1', 'os' => 'Windows 11', 'agent' => '1', 'python' => '2']);
    }

    private function storePython(string $target, string $version = '3.14.1+1'): void
    {
        File::ensureDirectoryExists($this->storage);
        File::put("$this->storage/python-$target.tar.gz", 'python');
        $path = "$this->storage/python.json";
        $manifest = File::exists($path) ? File::json($path) : [];
        File::put($path, json_encode([...$manifest, $target => ['version' => $version, 'file' => "python-$target.tar.gz", 'sha256' => hash('sha256', 'python')]]));
    }

    private function gateway(Agent ...$online): void
    {
        Cache::forget('agents.online');
        Http::fake(['127.0.0.1:*/api?*' => function ($request) use ($online) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $action = json_decode(base64_decode($query['token']), true)['action'];

            return Http::response($action === 'online' ? array_fill_keys(array_column($online, 'id'), 1) : ['done' => true]);
        }]);
    }

    // ---------------------------------------------------------------- Enrollment

    public function test_computer_is_recognized_or_added(): void
    {
        $known = Client::create(['name' => 'PC1', 'hostname' => 'pc1.lab.test', 'type' => 'windows']);
        $answer = $this->enroll('PC1')->assertOk()->json();
        $agent = Agent::find($answer['agent']);
        $this->assertTrue($agent->client->is($known));
        $this->assertSame($answer['secret'], $agent->secret);
        $this->assertStringNotContainsString($answer['secret'], $agent->getRawOriginal('secret'));

        $new = Agent::find($this->enroll('NEW')->assertOk()->json('agent'))->client;
        $this->assertSame(['NEW', 'windows'], [$new->name, $new->type]);
    }

    public function test_installer_works_for_a_limited_number_of_computers_and_time(): void
    {
        $agents = app(Agents::class);
        $computer = ['os' => 'x', 'target' => 'linux-x86_64'];
        $token = $agents->createEnrollment(null, 2, 1);
        $agents->enroll([...$computer, 'token' => $token, 'hostname' => 'a'], null);
        $agents->enroll([...$computer, 'token' => $token, 'hostname' => 'b'], null);
        $this->postJson('/api/agent/enroll', [...$computer, 'token' => $token, 'hostname' => 'c'])->assertForbidden();

        $token = $agents->createEnrollment(null, 1, 1);
        $this->travel(2)->days();
        $this->postJson('/api/agent/enroll', [...$computer, 'token' => $token, 'hostname' => 'c'])->assertForbidden();
    }

    public function test_agent_is_only_replaced_with_an_installer_for_its_computer(): void
    {
        $this->gateway();
        $agent = $this->agent();
        $this->enroll('PC1.lab.test')->assertForbidden();
        $this->assertModelExists($agent);

        $this->enroll('PC1', $agent->client)->assertOk();
        $this->assertModelMissing($agent);
    }

    // ------------------------------------------------------------- Authentication

    public function test_check_in_needs_a_valid_token_that_was_not_used(): void
    {
        $agent = $this->agent();
        $token = $this->token($agent);
        $answer = $this->checkIn($token)->assertOk()->json();
        $this->assertStringStartsWith('wss://panel.lab.test/remote-gateway/agent?', $answer['gateway']);
        $this->assertSame('1', $agent->fresh()->version);
        $this->checkIn($token)->assertUnauthorized();

        foreach ([
            'wrong secret' => $this->token($agent, secret: 'other'),
            'no algorithm' => $this->token($agent, head: ['alg' => 'none']),
            'expired' => $this->token($agent, ['iat' => time() - 600, 'exp' => time() - 540]),
            'valid for too long' => $this->token($agent, ['exp' => time() + 86400]),
            'from the future' => $this->token($agent, ['iat' => time() + 600, 'exp' => time() + 660]),
            'for something else' => $this->token($agent, ['aud' => 'other']),
            'unknown agent' => $this->token($agent, head: ['kid' => '00000000-0000-4000-8000-000000000000']),
            'not a token' => 'a.b.c',
        ] as $case => $wrong) {
            $this->assertSame(401, $this->checkIn($wrong)->status(), $case);
        }
        $this->flushHeaders()->getJson('/api/agent/files/agent')->assertUnauthorized();
    }

    public function test_signature_belongs_to_its_purpose(): void
    {
        parse_str(parse_url(app(Agents::class)->gatewayUrl($this->agent()), PHP_URL_QUERY), $query);
        $sign = fn (string $purpose) => hash_hmac('sha256', "$purpose{$query['expires']}.{$query['token']}", hex2bin(config('remote.key')));
        $this->assertSame($sign('agent.'), $query['signature']);
        $this->assertNotSame($sign('session.'), $query['signature']);
    }

    // -------------------------------------------------------------------- Updates

    public function test_update_is_offered_to_an_old_agent(): void
    {
        $agent = $this->agent();
        $this->assertNull($this->checkIn($this->token($agent))->json('update'), 'There is no Python for it');

        $this->storePython('windows-x86_64');
        $offer = $this->checkIn($this->token($agent))->json('update');
        $this->assertFalse($offer['now']);
        $file = $this->withToken($this->token($agent))->get('/api/agent/'.$offer['agent']['path'])->assertOk();
        $this->assertSame($offer['agent']['sha256'], hash_file('sha256', $file->baseResponse->getFile()->getPathname()));

        config(['agent.update_clients' => false]);
        $this->assertNull($this->checkIn($this->token($agent))->json('update'));

        $this->gateway($agent);
        app(Agents::class)->requestUpdate($agent);
        $this->assertTrue($this->checkIn($this->token($agent))->json('update.now'));
        $this->assertNull($this->checkIn($this->token($agent))->json('update'), 'It is only asked for once');

        config(['agent.update_clients' => true]);
        $agent->update(['version' => $offer['agent']['version'], 'python' => $offer['python']['version']]);
        $this->assertNull(app(Agents::class)->offer($agent));
    }

    public function test_new_python_replaces_the_stored_one(): void
    {
        $this->storePython('linux-x86_64', '3.14.1+20260101');
        $name = fn (string $version, string $system) => "cpython-$version-$system-install_only_stripped.tar.gz";
        $asset = fn (string $name, string $content) => ['name' => $name, 'digest' => 'sha256:'.hash('sha256', $content), 'browser_download_url' => "https://download.test/$name"];
        $assets = [
            $asset($name('3.13.9+20260201', 'x86_64-unknown-linux-gnu'), 'old series'),
            $asset($name('3.14.2+20260201', 'x86_64-unknown-linux-gnu-freethreaded'), 'other build'),
            $asset($name('3.14.2+20260201', 'x86_64-unknown-linux-gnu'), 'new'),
            $asset($name('3.14.2+20260201', 'aarch64-apple-darwin'), 'expected'),
        ];
        Http::fake(['api.github.com/*' => Http::response(['assets' => $assets]), 'download.test/*' => Http::response('new')]);

        $packages = app(AgentPackages::class);
        $this->assertStringContainsString('was replaced with 3.14.2', $packages->updateRuntimes()[0]);
        $this->assertSame('new', file_get_contents($packages->python('linux-x86_64')['file']));
        $this->assertFileDoesNotExist("$this->storage/python-linux-x86_64.tar.gz");
        $this->assertStringContainsString('is the newest', $packages->updateRuntimes()[0]);

        try {
            $packages->updateRuntimes(['macos-aarch64']);
            $this->fail('A damaged file was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('checksum', $e->getMessage());
        }
        $this->assertNull($packages->python('macos-aarch64'));
        $this->assertSame([], File::glob("$this->storage/download-*"));
    }

    // ------------------------------------------------------------------ Installers

    public function test_installer_contains_what_the_system_needs(): void
    {
        $packages = app(AgentPackages::class);
        $config = ['server' => 'https://panel.lab.test', 'token' => 'abc'];
        foreach (['windows-x86_64', 'linux-x86_64'] as $target) {
            $this->storePython($target);
            [$path, $name] = $packages->installer($target, $config);
            $this->assertStringContainsString($target, $name);
            $this->assertSame(0600, fileperms($path) & 0777);
            if ($target === 'windows-x86_64') {
                $zip = new ZipArchive;
                $zip->open($path);
                $read = fn (string $file) => $zip->getFromName("spherealm-agent/$file");
                $this->assertNotFalse($read('install.cmd'));
            } else {
                $tar = new PharData($path);
                $read = fn (string $file) => $tar["spherealm-agent/$file"]->getContent();
                $this->assertNotEmpty($read('install.sh'));
            }
            $this->assertSame(['abc', $target], [json_decode($read('config.json'))->token, json_decode($read('config.json'))->target]);
            $this->assertSame($packages->agent()['version']." 3.14.1+1\n", $read('versions'));
            $this->assertSame('python', $read('python.tar.gz'));
            unlink($path);
        }
    }

    public function test_installer_is_downloaded_once_by_the_one_who_asked(): void
    {
        $this->gateway();
        $this->storePython('linux-x86_64');
        $admin = $this->signIn('View:Settings');
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));

        $page = Livewire::test(SettingsPage::class)
            ->callAction(TestAction::make('downloadAgent')->schemaComponent('agents', 'form'), ['target' => 'linux-x86_64', 'uses' => 5, 'days' => 2])
            ->assertHasNoFormErrors();
        $url = $page->effects['redirect'];
        $this->assertStringContainsString('/agent-installer/', $url);

        $this->signIn('View:Settings');
        $this->get($url)->assertForbidden();
        $this->flushSession(); // would belong to the other user
        $this->actingAs($admin, 'web')->get($url)->assertOk()->assertDownload('spherealm-agent-linux-x86_64.tar');
        $this->get($url)->assertNotFound();
        $this->assertDatabaseHas('agent_enrollments', ['uses' => 5]);
    }

    public function test_installer_needs_an_encrypted_address(): void
    {
        $this->gateway();
        config(['agent.url' => 'http://panel.lab.test']);
        $this->signIn('View:Settings')->assignRole(Role::findOrCreate('super_admin', 'web'));
        Livewire::test(SettingsPage::class)
            ->callAction(TestAction::make('downloadAgent')->schemaComponent('agents', 'form'), ['target' => 'linux-x86_64', 'uses' => 1, 'days' => 1])
            ->assertNotified('The installer cannot be made')->assertNoRedirect();
    }

    // ---------------------------------------------------------------------- Pages

    public function test_row_of_a_device_opens_its_agent_data_and_has_no_connect_buttons(): void
    {
        [$online, $offline] = [$this->agent('ON')->client, $this->agent('OFF')->client];
        $without = Client::create(['name' => 'BARE', 'type' => 'linux', 'ip' => '192.0.2.9']);
        $this->gateway($online->agent);
        $this->signIn('ViewAny:Client', 'View:Client', 'Update:Client', 'Manage:Agent');
        $list = Livewire::test(ListClients::class)
            ->assertTableActionDoesNotExist('remoteControl')->assertTableActionDoesNotExist('connect')
            ->assertTableActionVisible('agentData', $online)->assertTableActionVisible('agentData', $offline)
            ->assertTableActionHidden('agentData', $without)->assertTableActionVisible('edit', $online);
        $table = $list->instance()->getTable();
        foreach ([$online, $offline] as $client) {
            $this->assertSame(ClientResource::getUrl('agent', ['record' => $client]), $table->getRecordUrl($client));
            Livewire::test(ManageAgent::class, ['record' => $client->id])->assertOk()->assertActionVisible('device');
        }
        $this->assertSame(ClientResource::getUrl('view', ['record' => $without]), $table->getRecordUrl($without));
        $this->assertNull($table->getRecordAction($online));

        $this->signIn('ViewAny:Client', 'View:Client');
        $list = Livewire::test(ListClients::class)->assertTableActionHidden('agentData', $online);
        $this->assertSame(ClientResource::getUrl('view', ['record' => $online]), $list->instance()->getTable()->getRecordUrl($online));
    }

    public function test_connect_buttons_of_the_device_page_depend_on_the_agent_and_the_permission(): void
    {
        [$online, $offline] = [$this->agent('ON')->client, $this->agent('OFF')->client];
        $without = Client::create(['name' => 'BARE', 'type' => 'linux', 'ip' => '192.0.2.9']);
        $this->gateway($online->agent);
        $this->signIn('ViewAny:Client', 'View:Client', 'Manage:Agent');
        $page = fn (Client $client) => Livewire::test(ViewClient::class, ['record' => $client->id])->assertOk();
        $page($online)->assertSee('Connected')->assertActionVisible('remoteControl')->assertActionVisible('agentData')
            ->assertActionHidden('connect')->assertActionHidden('edit')->assertActionHidden('delete');
        $page($offline)->assertSee('Offline')->assertActionHidden('remoteControl')->assertActionVisible('agentData')->assertActionVisible('connect');
        $page($without)->assertSee('No agent is installed')->assertSee('22 (default)')
            ->assertActionHidden('remoteControl')->assertActionHidden('agentData')->assertActionVisible('connect');

        // Without the permission for the agent the direct connection is left.
        $this->signIn('ViewAny:Client', 'View:Client', 'Update:Client');
        $page($online)->assertActionHidden('remoteControl')->assertActionHidden('agentData')->assertActionVisible('connect')
            ->callAction('edit', ['description' => 'Reception'])->assertHasNoActionErrors()->assertSee('Reception');
        $this->assertSame('Reception', $online->fresh()->description);

        $this->signIn('ViewAny:Client');
        Livewire::test(ViewClient::class, ['record' => $online->id])->assertForbidden();
    }

    public function test_phone_is_enrolled_with_a_qr_code(): void
    {
        $this->gateway();
        $this->signIn('View:Settings')->assignRole(Role::findOrCreate('super_admin', 'web'));
        config(['agent.android_app' => "$this->storage/app.apk"]);
        $page = Livewire::test(SettingsPage::class)
            ->callAction(TestAction::make('connectPhone')->schemaComponent('agents', 'form'), ['uses' => 1, 'days' => 1])
            ->assertActionMounted('phoneCode')->assertMountedActionModalSeeHtml('data:image/svg+xml;base64,')->assertMountedActionModalSee('not stored on this server');
        $token = $page->instance()->mountedActions[0]['arguments']['token'];
        $page->assertMountedActionModalSee("https://panel.lab.test/agent-app#$token");

        // The computer with this name keeps its place.
        $computer = Client::create(['name' => 'Pixel-8-ab12', 'type' => 'windows']);
        $phone = ['token' => $token, 'hostname' => 'Pixel-8-ab12', 'os' => 'Android 15', 'target' => 'android'];
        $answer = $this->postJson('/api/agent/enroll', $phone)->assertOk()->json();
        $this->postJson('/api/agent/enroll', $phone)->assertForbidden();
        $agent = Agent::find($answer['agent']);
        $this->assertNull($computer->fresh()->agent);
        $this->assertSame('android', $agent->client->type);

        $this->withToken($this->token($agent, secret: $answer['secret']))
            ->postJson('/api/agent/check-in', ['hostname' => 'Pixel-8-ab12', 'os' => 'Android 15', 'agent' => '0.0.1'])
            ->assertOk()->assertJsonPath('update', null);
        $this->assertFalse(app(Agents::class)->isCurrent($agent->fresh()));
        Livewire::test(SettingsPage::class)->assertSee('install the new version on the device');
    }

    public function test_phone_gets_the_app_without_signing_in(): void
    {
        config(['agent.android_app' => "$this->storage/app.apk"]);
        $this->get('/agent-app')->assertOk()->assertSee('not stored on this server')->assertSee('panel.lab.test');
        $this->get('/agent-app/download')->assertNotFound();
        File::ensureDirectoryExists($this->storage);
        File::put("$this->storage/app.apk", 'app');
        $this->get('/agent-app')->assertSee('Download SpheRealm Agent');
        $this->get('/agent-app/download')->assertOk()->assertHeader('Content-Type', 'application/vnd.android.package-archive');
    }

    public function test_phone_has_no_remote_control(): void
    {
        $phone = Client::create(['name' => 'Pixel', 'type' => 'android']);
        $agent = $phone->agent()->create(['secret' => 'secret', 'target' => 'android', 'hostname' => 'Pixel', 'version' => '0.1.0']);
        $this->gateway($agent);
        $this->signIn('ViewAny:Client', 'View:Client', 'Manage:Agent');
        Livewire::test(ViewClient::class, ['record' => $phone->id])
            ->assertActionVisible('agentData')->assertActionHidden('remoteControl')->assertActionHidden('connect');
        Livewire::test(ManageAgent::class, ['record' => $phone->id])->assertOk()->assertSee('data-mobile="1"', false)->assertActionHidden('connect');
    }

    public function test_only_unix_has_a_terminal_to_choose(): void
    {
        $agent = $this->agent();
        $this->gateway($agent);
        $this->signIn('ViewAny:Client', 'View:Client', 'Manage:Agent');
        foreach (['windows-x86_64' => 0, 'linux-x86_64' => 1, 'macos-aarch64' => 1, 'android' => 0] as $target => $unix) {
            $agent->update(['target' => $target]);
            Livewire::test(ManageAgent::class, ['record' => $agent->client_id])->assertOk()->assertSee("data-unix=\"$unix\"", false);
        }
    }

    public function test_agent_page_needs_its_permission(): void
    {
        $agent = $this->agent();
        $this->gateway($agent);
        $this->signIn('ViewAny:Client', 'View:Client');
        Livewire::test(ManageAgent::class, ['record' => $agent->client_id])->assertForbidden();

        $this->signIn('ViewAny:Client', 'View:Client', 'Manage:Agent');
        $url = Livewire::test(ManageAgent::class, ['record' => $agent->client_id])->assertOk()
            ->assertActionVisible('connect')->call('connection')->effects['returns'][0];
        $this->assertStringContainsString('/remote-gateway/session?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('Teszt Elek', json_decode(base64_decode($query['token']), true)['user']);
    }

    public function test_last_known_data_is_kept_and_shown_while_the_agent_is_offline(): void
    {
        $this->freezeSecond();
        $agent = $this->agent();
        $this->gateway();
        $tell = fn (array $body) => $this->withToken($this->token($agent))->postJson('/api/agent/data', $body);
        $tell(['name' => 'system.info', 'data' => ['hostname' => 'PC1', 'uptime' => 1]])->assertOk();
        $this->travel(1)->hours();
        $tell(['name' => 'system.info', 'data' => ['hostname' => 'PC1', 'uptime' => 1]])->assertOk();
        $tell(['name' => 'process.list', 'data' => []])->assertUnprocessable();
        $tell(['name' => 'system.info', 'data' => 'text'])->assertUnprocessable();
        $this->flushHeaders()->postJson('/api/agent/data', ['name' => 'system.info', 'data' => []])->assertUnauthorized();
        $this->assertDatabaseCount('agent_data', 1);
        $this->assertTrue($agent->fresh()->seen_at->equalTo(now()));

        $this->signIn('ViewAny:Client', 'View:Client', 'Manage:Agent');
        $page = Livewire::test(ManageAgent::class, ['record' => $agent->client_id])->assertOk();
        // The time is the one of the last answer, also when nothing has changed in it.
        $this->assertSame(
            ['system.info' => ['data' => ['hostname' => 'PC1', 'uptime' => 1], 'at' => now()->getTimestampMs()]],
            $page->call('lastKnown')->effects['returns'][0],
        );
        $page->call('keep', 'system.info', '{"hostname":"NEW"}');
        $this->assertSame('NEW', $agent->data()->sole()->data['hostname']);
        $page->call('keep', 'process.list', '[]')->assertStatus(422);

        $this->gateway($agent);
        app(Agents::class)->remove($agent);
        $this->assertDatabaseCount('agent_data', 0);
    }

    public function test_settings_of_agents_are_checked(): void
    {
        $this->gateway();
        $this->signIn('View:Settings')->assignRole(Role::findOrCreate('super_admin', 'web'));
        Livewire::test(SettingsPage::class)
            ->fillForm(['agent_url' => 'http://panel.lab.test', 'agent_ca' => 'nonsense'])
            ->call('save')->assertHasFormErrors(['agent_url', 'agent_ca']);
    }
}
