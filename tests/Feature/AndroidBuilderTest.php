<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings as SettingsPage;
use App\Models\User;
use App\Services\AgentPackages;
use App\Services\AndroidBuilder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

/** The tools of the build are faked: what they get, and what the panel does with their results. */
class AndroidBuilderTest extends TestCase
{
    private string $storage;

    /** @var array<string> the programs that ran */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/android-'.uniqid();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.env' => 'local',
            'agent.storage' => $this->storage,
            'agent.android_app' => "$this->storage/spherealm-agent.apk",
            'agent.android_sdk' => "$this->storage/sdk",
            'agent.android_java_home' => '/jdk',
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

    private function sdk(): void
    {
        File::ensureDirectoryExists("$this->storage/sdk/platforms/android-35");
        File::ensureDirectoryExists("$this->storage/sdk/build-tools/35.0.0");
    }

    private function tools(bool $buildWorks = true): void
    {
        $certificate = null;
        Process::fake(function (PendingProcess $process) use (&$certificate, $buildWorks) {
            $command = $process->command;
            $this->ran[] = basename($command[0]).' '.($command[1] ?? '');
            if ($command === ['/jdk/bin/java', '-version']) {
                return Process::result(errorOutput: 'openjdk version "17.0.13" 2024-10-15');
            }
            if ($command[1] === '-genkeypair') {
                $this->assertNotEmpty($process->environment['SPHEREALM_KEY_PASSWORD']);
                File::put($command[array_search('-keystore', $command) + 1], 'key');
                $key = openssl_pkey_new(['private_key_bits' => 2048]);
                openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'test'], $key), null, $key, 1), $certificate);
            }
            if ($command[1] === '-exportcert') {
                return Process::result($certificate);
            }
            if ($command[1] === 'gradlew') {
                $this->assertSame("$this->storage/android/signing.p12", $process->environment['SPHEREALM_KEYSTORE']);
                $this->assertStringStartsWith('sdk.dir=', File::get("$process->path/local.properties"));
                if (! $buildWorks) {
                    return Process::result(errorOutput: 'FAILURE', exitCode: 1);
                }
                File::ensureDirectoryExists("$process->path/app/build/outputs/apk/release");
                File::put("$process->path/app/build/outputs/apk/release/app-release.apk", 'apk');
            }

            return Process::result();
        });
    }

    public function test_key_is_made_at_the_first_build_and_kept(): void
    {
        $this->sdk();
        $this->tools();
        $builder = app(AndroidBuilder::class);
        $this->assertTrue($builder->needsBuild());

        $first = $builder->build(fn () => null);
        $this->assertSame($builder->sourceVersion(), $first['version']);
        $this->assertSame('apk', File::get(config('agent.android_app')));
        $this->assertSame($first['version'], app(AgentPackages::class)->android()['version']);
        $this->assertFalse($builder->needsBuild());
        $this->assertSame('done', $builder->status()['state']);
        $this->assertMatchesRegularExpression('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', $builder->key()['fingerprint']);
        $this->assertSame(0700, fileperms("$this->storage/android") & 0777);
        $this->assertSame(0600, fileperms("$this->storage/android/signing.json") & 0777);
        $this->assertDirectoryDoesNotExist("$this->storage/android/work");

        $second = $builder->build(fn () => null);
        $this->assertSame($first['fingerprint'], $second['fingerprint']);
        $this->assertCount(1, array_filter($this->ran, fn ($line) => str_contains($line, '-genkeypair')));
    }

    public function test_lost_key_is_not_replaced_silently(): void
    {
        $this->sdk();
        $this->tools();
        $builder = app(AndroidBuilder::class);
        $old = $builder->build(fn () => null)['fingerprint'];
        File::delete($builder->keyPath());

        try {
            $builder->build(fn () => null);
            $this->fail('A new key was made.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Restore it from a backup', $e->getMessage());
        }
        $this->assertSame('failed', $builder->status()['state']);
        $this->assertNotSame($old, $builder->build(fn () => null, newKey: true)['fingerprint']);
    }

    public function test_failed_build_keeps_the_old_app(): void
    {
        $this->sdk();
        $this->tools();
        app(AndroidBuilder::class)->build(fn () => null);
        $this->tools(buildWorks: false);

        $this->expectExceptionMessage('The build failed');
        try {
            app(AndroidBuilder::class)->build(fn () => null);
        } finally {
            $this->assertSame('apk', File::get(config('agent.android_app')));
        }
    }

    public function test_missing_tools_are_told_and_do_not_stop_an_update(): void
    {
        Process::fake(['*' => Process::result(exitCode: 127)]);
        $problems = app(AndroidBuilder::class)->problems();
        $this->assertCount(2, $problems);
        $this->assertStringContainsString('Java 17', $problems[0]);
        $this->artisan('agents:android --if-changed')->expectsOutputToContain('not built')->assertSuccessful();
        $this->artisan('agents:android')->assertFailed();
    }

    public function test_build_waits_for_the_scheduler(): void
    {
        $this->sdk();
        $this->tools();
        $this->artisan('agents:android --if-requested')->assertSuccessful();
        $this->assertNull(app(AndroidBuilder::class)->built());

        $user = User::create(['name' => 'admin', 'email' => 'admin@lab.test', 'password' => 'x']);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user, 'web');
        Livewire::test(SettingsPage::class)
            ->assertSee('Not built yet')
            ->callAction(TestAction::make('buildAndroid')->schemaComponent('android', 'form'))
            ->assertNotified('The build starts within a minute')
            ->assertSee('Waiting');

        $this->artisan('agents:android --if-requested')->expectsOutputToContain('Back up')->assertSuccessful();
        $this->assertNotNull(app(AndroidBuilder::class)->built());
        Livewire::test(SettingsPage::class)->assertSee('SHA-256')->assertDontSee('Not built yet');
    }

    public function test_sdk_is_installed_from_google_with_a_checked_file(): void
    {
        $zip = "$this->storage/tools.zip";
        File::ensureDirectoryExists($this->storage);
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE);
        $archive->addFromString('cmdline-tools/bin/sdkmanager', '#!/bin/sh');
        $archive->close();
        $os = ['Linux' => 'linux', 'Darwin' => 'macosx'][PHP_OS_FAMILY];
        $listing = fn (string $sha1) => '<sdk:sdk-repository xmlns:sdk="x"><remotePackage path="cmdline-tools;latest"><archives><archive><complete>'
            ."<checksum type=\"sha1\">$sha1</checksum><url>tools.zip</url></complete><host-os>$os</host-os></archive></archives></remotePackage></sdk:sdk-repository>";
        Http::fake([
            '*/repository2-3.xml' => Http::sequence()->push($listing(str_repeat('0', 40)))->push($listing(sha1_file($zip))),
            '*/tools.zip' => fn () => Http::response(File::get($zip)), // a new body for every request
        ]);
        $this->tools();

        $this->artisan('agents:android --setup --no-interaction')->expectsOutputToContain('checksum')->assertFailed();
        $this->assertFileDoesNotExist("$this->storage/sdk/cmdline-tools/latest/bin/sdkmanager");

        $this->artisan('agents:android --setup --no-interaction --if-requested')->expectsOutputToContain('The Android SDK is ready')->doesntExpectOutputToContain('wrong')->assertSuccessful();
        $this->assertSame(0755, fileperms("$this->storage/sdk/cmdline-tools/latest/bin/sdkmanager") & 0777);
        $this->assertContains('sdkmanager --sdk_root='.$this->storage.'/sdk', $this->ran);
    }
}
