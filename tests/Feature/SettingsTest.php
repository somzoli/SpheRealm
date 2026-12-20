<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings as SettingsPage;
use App\Models\Settings;
use App\Models\User;
use App\Services\AppSettings;
use App\Services\RemoteAccess;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Uses a database in memory. */
class SettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'remote.key' => null,
        ]);
        // Nothing listens here: no test may reach the directory of the developer.
        $unused = ['hosts' => ['127.0.0.1'], 'port' => 1, 'use_ssl' => false, 'password' => 'from-env'];
        config(['ldap.connections' => array_map(fn ($connection) => [...$connection, ...$unused], config('ldap.connections'))]);
        $this->artisan('migrate');
        $this->signIn('super_admin');
    }

    private function signIn(?string $role): User
    {
        $user = User::create(['name' => uniqid('u'), 'email' => uniqid().'@lab.test', 'password' => 'x']);
        $role && $user->assignRole(Role::findOrCreate($role, 'web'));
        $this->actingAs($user, 'web');

        return $user;
    }

    public function test_saved_settings_replace_the_configuration(): void
    {
        $key = str_repeat('ab', 32);
        Livewire::test(SettingsPage::class)->assertOk()->assertDontSee('from-env')
            ->fillForm([
                'ldap_hosts' => ['127.0.0.1', 'localhost'], 'ldap_encryption' => 'ssl', 'ldap_port' => 1, 'ldap_timeout' => 1,
                'ldap_base_dn' => 'DC=lab,DC=test', 'ldap_servers' => 'CN=PCs,DC=lab,DC=test',
                'mail_mailer' => 'smtp', 'mail_host' => 'mail.lab.test', 'mail_port' => 465, 'mail_scheme' => 'smtps',
                'mail_username' => 'panel', 'mail_password' => 'titok, "é"',
                'log_level' => 'error', 'log_channel' => 'daily', 'log_days' => 30,
                'remote_key' => $key, 'remote_rdp_keyboard' => 'hu-hu-qwertz', 'remote_rdp_ignore_certificate' => false,
            ])
            ->call('save')->assertHasNoFormErrors()
            ->assertNotified('Saved, but the directory cannot be used')
            ->assertSet('data.mail_password', null)->assertSet('data.remote_key', null);

        // The next request starts with the configuration of the files.
        config(['ldap.connections.default.password' => 'other', 'ldap.connections.ldap.password' => 'other', 'remote.key' => null, 'mail.mailers.smtp.password' => null, 'mail.mailers.smtp.url' => 'smtp://old']);
        app(AppSettings::class)->load();

        foreach (['default', 'ldap'] as $name) {
            $connection = config("ldap.connections.$name");
            $this->assertSame([['127.0.0.1', 'localhost'], 1, true, false, 'DC=lab,DC=test', 'from-env'], [
                $connection['hosts'], $connection['port'], $connection['use_ssl'], $connection['use_tls'], $connection['base_dn'], $connection['password'],
            ]);
        }
        $this->assertSame(['mail.lab.test', 465, 'smtps', 'titok, "é"', null], [
            config('mail.mailers.smtp.host'), config('mail.mailers.smtp.port'), config('mail.mailers.smtp.scheme'),
            config('mail.mailers.smtp.password'), config('mail.mailers.smtp.url'),
        ]);
        $this->assertSame(['daily', 'error', 'error', 30], [
            config('logging.default'), config('logging.channels.daily.level'), config('ldap.logging.level'), config('logging.channels.daily.days'),
        ]);
        $this->assertSame([$key, false, 'hu-hu-qwertz'], [config('remote.key'), config('remote.rdp_ignore_certificate'), config('remote.rdp_keyboard')]);
        $this->assertTrue((new RemoteAccess)->isConfigured());
        $this->assertSame('CN=PCs,DC=lab,DC=test', Settings::where('option', 'ldap_servers')->value('value'));

        $stored = Settings::pluck('value')->implode(' ');
        foreach (['from-env', 'titok', $key] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_empty_secret_keeps_the_saved_one(): void
    {
        $settings = app(AppSettings::class);
        $settings->save(['mail_username' => 'a', 'mail_password' => 'one']);
        $this->assertSame(['mail_username'], $settings->save(['mail_username' => 'b', 'mail_password' => null]));
        $this->assertSame('one', config('mail.mailers.smtp.password'));

        // Without a username there is no login, so the password goes too.
        $settings->save(['mail_username' => null, 'mail_password' => null]);
        $this->assertNull(config('mail.mailers.smtp.password'));
    }

    public function test_certificate_of_the_mail_server_can_be_accepted_unverified(): void
    {
        $ssl = function (bool $verify) {
            app(AppSettings::class)->save(['mail_verify_peer' => $verify]);
            Mail::forgetMailers();

            return Mail::mailer('smtp')->getSymfonyTransport()->getStream()->getStreamOptions()['ssl'] ?? [];
        };
        $this->assertArrayNotHasKey('verify_peer', $ssl(true));
        $this->assertSame([false, false], [$ssl(false)['verify_peer'], $ssl(false)['verify_peer_name']]);
    }

    public function test_wrong_values_are_refused(): void
    {
        Livewire::test(SettingsPage::class)
            ->fillForm(['ldap_hosts' => ['dc1/../x'], 'ldap_port' => 70000, 'remote_key' => 'short', 'remote_url' => 'http://x', 'mail_from_address' => 'x'])
            ->call('save')
            ->assertHasFormErrors(['ldap_port', 'remote_key', 'remote_url', 'mail_from_address'])
            ->assertNotNotified('Settings saved');
        $this->assertNull(Settings::find('ldap_port'));
    }

    public function test_settings_are_tried_without_saving(): void
    {
        Http::fake(['*' => Http::response(status: 404)]);
        $page = Livewire::test(SettingsPage::class)->fillForm(['remote_gateway_port' => 1, 'remote_guacd_port' => 1, 'ldap_timeout' => 1]);
        $page->callAction(TestAction::make('testRemote')->schemaComponent('gateway'))
            ->assertNotified('It does not work');
        $this->assertNull(Settings::find('remote_gateway_port'));
    }

    public function test_only_super_admins_change_settings(): void
    {
        $user = $this->signIn(null);
        Livewire::test(SettingsPage::class)->assertForbidden();

        $user->givePermissionTo(Permission::findOrCreate('View:Settings', 'web'));
        Livewire::test(SettingsPage::class)->assertOk()->call('save')->assertForbidden();
    }

    public function test_group_can_be_reset_to_env(): void
    {
        app(AppSettings::class)->save(['ldap_port' => 636, 'ldap_servers' => 'CN=x', 'log_level' => 'error']);
        $this->artisan('settings:clear', ['group' => 'ldap'])->assertSuccessful();
        $this->assertNull(Settings::find('ldap_port'));
        $this->assertNotNull(Settings::find('ldap_servers')); // not in .env
        $this->assertNotNull(Settings::find('log_level'));
    }
}
