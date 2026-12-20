<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use ZipArchive;

/**
 * Builds and signs the Android app (android/) on this server.
 *
 * The signing key is made at the first build and kept in storage/app/agents/android. Android only
 * installs an update that is signed with the same key, so it has to be kept and backed up: with a
 * new key every phone has to remove the app and be connected again.
 *
 * Needs Java 17 or later, and an Android SDK that setupSdk() can install. Builds run from the
 * scheduler or the command line, never in a request of the panel, because they take minutes.
 */
class AndroidBuilder
{
    public const PLATFORM = 'platforms;android-35';

    public const BUILD_TOOLS = 'build-tools;35.0.0';

    private const REPOSITORY = 'https://dl.google.com/android/repository/';

    private const ALIAS = 'spherealm';

    // ---------------------------------------------------------------------- State

    /** The source of the app. Its version contains a hash of it, so every change is a new version. */
    public function sourceVersion(): string
    {
        $source = config('agent.android_source');
        $hash = hash_init('sha256');
        $files = Finder::create()->files()->in($source)->ignoreDotFiles(false)
            ->exclude(['build', '.gradle', '.kotlin', '.idea'])->notName(['local.properties', 'keystore.properties', '*.jks', '*.keystore', '*.p12'])
            ->sortByName();
        foreach ($files as $file) {
            $name = str_replace('\\', '/', $file->getRelativePathname());
            hash_update($hash, $name."\0".$file->getSize()."\0".$file->getContents());
        }

        return trim(file_get_contents("$source/VERSION")).'+'.substr(hash_final($hash), 0, 8);
    }

    /** @return array{version: string, sha256: string, built: string, fingerprint: string} | null the app that is offered to the phones */
    public function built(): ?array
    {
        $app = $this->json('app.json');

        return $app && is_file(config('agent.android_app')) ? $app : null;
    }

    /** @return array{created: string, fingerprint: string} | null */
    public function key(): ?array
    {
        $key = $this->json('signing.json');

        return $key && is_file($this->path('signing.p12')) ? ['created' => $key['created'], 'fingerprint' => $key['fingerprint']] : null;
    }

    /** @return array{state: string, message: ?string, time: string} | null queued, building, done or failed */
    public function status(): ?array
    {
        return $this->json('status.json');
    }

    public function needsBuild(): bool
    {
        return ($this->built()['version'] ?? null) !== $this->sourceVersion();
    }

    /** A build in the scheduler, within a minute. */
    public function request(): void
    {
        $this->setStatus('queued', 'Waiting for the scheduler.');
    }

    public function isRequested(): bool
    {
        return ($this->status()['state'] ?? null) === 'queued';
    }

    public function log(): string
    {
        return is_file($path = $this->path('build.log')) ? file_get_contents($path) : '';
    }

    public function keyPath(): string
    {
        return $this->path('signing.p12');
    }

    // ------------------------------------------------------------------ Toolchain

    /** @return array<string> what is missing for a build */
    public function problems(): array
    {
        $problems = [];
        if (PHP_OS_FAMILY === 'Linux' && in_array(php_uname('m'), ['aarch64', 'arm64'])) {
            $problems[] = 'The Android SDK has no build tools for Linux on ARM: build on an x86-64 server.';
        }
        if (! $this->javaVersion()) {
            $problems[] = 'Java 17 or later is missing: install it (apt install openjdk-17-jdk-headless), or set AGENT_ANDROID_JAVA_HOME.';
        }
        $sdk = $this->sdk();
        foreach ([self::PLATFORM, self::BUILD_TOOLS] as $package) {
            if (! is_dir($sdk.'/'.str_replace(';', '/', $package))) {
                $problems[] = "The Android SDK is not ready in $sdk: run php artisan agents:android --setup";
                break;
            }
        }

        return $problems;
    }

    public function javaVersion(): ?int
    {
        $result = Process::env($this->environment())->timeout(60)->run([$this->java('java'), '-version']);
        // openjdk version "17.0.13", or "1.8.0_412" for the old numbering
        if (! $result->successful() || ! preg_match('/version "(?:1\.)?(\d+)/', $result->errorOutput().$result->output(), $match)) {
            return null;
        }

        return (int) $match[1] >= 17 ? (int) $match[1] : null;
    }

    public function sdk(): string
    {
        return rtrim(config('agent.android_sdk') ?: $this->path('sdk'), '/');
    }

    /**
     * Get the command-line tools of Google, then the platform and the build tools. The licenses of
     * Google are accepted with it, so only call it when the administrator agreed.
     *
     * @param  callable(string): void  $say
     */
    public function setupSdk(callable $say): void
    {
        if (! $this->javaVersion()) {
            throw new RuntimeException('Install Java 17 or later first: apt install openjdk-17-jdk-headless');
        }
        $sdk = $this->sdk();
        $manager = "$sdk/cmdline-tools/latest/bin/sdkmanager";
        if (! is_file($manager)) {
            [$url, $sha1] = $this->commandLineTools();
            $say("Downloading $url");
            $temporary = $this->path('download-'.Str::random(16).'.zip');
            try {
                Http::timeout(900)->withOptions(['sink' => $temporary, 'allow_redirects' => false])->get($url)->throw();
                if (! hash_equals($sha1, sha1_file($temporary))) {
                    throw new RuntimeException('The checksum of the command-line tools is wrong.');
                }
                $unpacked = $this->path('unpack-'.Str::random(16));
                $zip = new ZipArchive;
                if ($zip->open($temporary) !== true || ! $zip->extractTo($unpacked)) {
                    throw new RuntimeException('The command-line tools cannot be unpacked.');
                }
                $zip->close();
                File::ensureDirectoryExists("$sdk/cmdline-tools");
                File::deleteDirectory("$sdk/cmdline-tools/latest");
                rename("$unpacked/cmdline-tools", "$sdk/cmdline-tools/latest");
                File::deleteDirectory($unpacked);
                foreach (File::files("$sdk/cmdline-tools/latest/bin") as $file) {
                    chmod($file->getPathname(), 0755); // zip files keep no permissions here
                }
            } finally {
                File::delete($temporary);
            }
        }

        $say('Accepting the licenses of the Android SDK');
        $this->run([$manager, "--sdk_root=$sdk", '--licenses'], input: str_repeat("y\n", 30), timeout: 300);
        $say('Installing '.self::PLATFORM.' and '.self::BUILD_TOOLS);
        $this->run([$manager, "--sdk_root=$sdk", self::PLATFORM, self::BUILD_TOOLS, 'platform-tools'], timeout: 1800);
        $say("The Android SDK is ready in $sdk");
    }

    /** @return array{0: string, 1: string} address and SHA-1 of the newest tools for this system */
    private function commandLineTools(): array
    {
        $os = ['Linux' => 'linux', 'Darwin' => 'macosx', 'Windows' => 'windows'][PHP_OS_FAMILY] ?? 'linux';
        $arch = in_array(php_uname('m'), ['aarch64', 'arm64']) ? 'aarch64' : 'x64';
        $xml = simplexml_load_string(Http::timeout(60)->get(self::REPOSITORY.'repository2-3.xml')->throw()->body());
        foreach ($xml->xpath('//remotePackage[@path="cmdline-tools;latest"]/archives/archive') ?: [] as $archive) {
            if ((string) $archive->{'host-os'} === $os && in_array((string) $archive->{'host-arch'}, ['', $arch], true)) {
                $file = (string) $archive->complete->url;
                if (preg_match('/^[\w.-]+\.zip$/', $file)) {
                    return [self::REPOSITORY.$file, (string) $archive->complete->checksum];
                }
            }
        }
        throw new RuntimeException('Google does not list command-line tools for this system.');
    }

    // ---------------------------------------------------------------------- Build

    /**
     * @param  callable(string): void  $say
     * @return array{version: string, sha256: string, built: string, fingerprint: string}
     */
    public function build(callable $say, bool $newKey = false): array
    {
        $lock = fopen($this->path('build.lock'), 'c');
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another build is running.');
        }
        $this->setStatus('building', 'Started.');
        try {
            if ($problems = $this->problems()) {
                throw new RuntimeException(implode(' ', $problems));
            }
            $key = $this->signingKey($say, $newKey);
            $version = $this->sourceVersion();
            $say("Building $version, the first build downloads Gradle and its packages (about 1 GB).");

            $work = $this->path('work');
            File::deleteDirectory($work);
            File::copyDirectory(config('agent.android_source'), $work);
            foreach (['build', 'app/build', '.gradle', '.kotlin'] as $old) {
                File::deleteDirectory("$work/$old");
            }
            File::delete(["$work/local.properties", "$work/keystore.properties"]);
            File::put("$work/local.properties", 'sdk.dir='.str_replace(['\\', ':'], ['\\\\', '\\:'], $this->sdk())."\n");

            $result = Process::path($work)->timeout(3600)
                ->env([...$this->environment(), 'SPHEREALM_KEYSTORE' => $this->keyPath(), 'SPHEREALM_KEY_PASSWORD' => $key['password']])
                ->run(['sh', 'gradlew', '--no-daemon', '--console=plain', 'assembleRelease', "-Pspherealm.version=$version"],
                    fn (string $type, string $output) => file_put_contents($this->path('build.log'), $output, FILE_APPEND));
            if (! $result->successful()) {
                throw new RuntimeException('The build failed, see its log: '.Str::of($this->log())->explode("\n")->filter()->reverse()
                    ->first(fn ($line) => str_contains($line, 'rror') || str_contains($line, 'wrong')) ?? 'gradle failed.');
            }
            $apk = "$work/app/build/outputs/apk/release/app-release.apk";
            if (! is_file($apk)) {
                throw new RuntimeException('The build did not make an app.');
            }
            $target = config('agent.android_app');
            File::ensureDirectoryExists(dirname($target));
            File::copy($apk, "$target.new");
            rename("$target.new", $target);
            $app = ['version' => $version, 'sha256' => hash_file('sha256', $target), 'built' => now()->toIso8601String(), 'fingerprint' => $key['fingerprint']];
            File::put($this->path('app.json'), json_encode($app, JSON_PRETTY_PRINT));
            File::deleteDirectory($work);
            $this->setStatus('done', "Version $version was built.");
            $say("Done: $target");

            return $app;
        } catch (\Throwable $e) {
            $this->setStatus('failed', $e->getMessage());
            throw $e;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{password: string, created: string, fingerprint: string} */
    private function signingKey(callable $say, bool $new): array
    {
        $key = $this->json('signing.json');
        if ($key && is_file($this->keyPath()) && ! $new) {
            return $key;
        }
        $previous = $this->json('app.json')['fingerprint'] ?? null;
        if ($previous && ! $new) {
            // Phones only update with the old one.
            throw new RuntimeException('The signing key of the earlier versions is missing from '.$this->keyPath().'. Restore it from a backup. '
                .'A new key (php artisan agents:android --new-key) means every phone has to remove the app and be connected again.');
        }

        $say('Creating the signing key of the app');
        $password = Str::random(40);
        File::delete([$this->keyPath(), $this->path('signing.json')]);
        $mask = umask(0077);
        try {
            $this->run([$this->java('keytool'), '-genkeypair', '-storetype', 'PKCS12', '-keystore', $this->keyPath(), '-alias', self::ALIAS,
                '-keyalg', 'RSA', '-keysize', '4096', '-validity', '36500', '-storepass:env', 'SPHEREALM_KEY_PASSWORD',
                '-dname', 'CN=SpheRealm Agent, O='.preg_replace('/[^\w .-]/', '', config('app.name') ?: 'SpheRealm')],
                environment: ['SPHEREALM_KEY_PASSWORD' => $password]);
            $certificate = $this->run([$this->java('keytool'), '-exportcert', '-rfc', '-keystore', $this->keyPath(), '-alias', self::ALIAS,
                '-storepass:env', 'SPHEREALM_KEY_PASSWORD'], environment: ['SPHEREALM_KEY_PASSWORD' => $password]);
            $fingerprint = openssl_x509_fingerprint($certificate, 'sha256') ?: throw new RuntimeException('The new key cannot be read.');
            $key = ['password' => $password, 'created' => now()->toIso8601String(), 'fingerprint' => implode(':', str_split(strtoupper($fingerprint), 2))];
            File::put($this->path('signing.json'), json_encode($key, JSON_PRETTY_PRINT));
        } finally {
            umask($mask);
        }

        return $key;
    }

    // -------------------------------------------------------------------- Helpers

    /** @return array<string, string> */
    private function environment(): array
    {
        return array_filter([
            'JAVA_HOME' => config('agent.android_java_home'),
            'ANDROID_HOME' => $this->sdk(),
            'GRADLE_USER_HOME' => config('agent.android_gradle_home') ?: $this->path('gradle'),
            'HOME' => getenv('HOME') ?: $this->path('home'), // the user of the web server may have none
        ]);
    }

    private function java(string $program): string
    {
        return ($home = config('agent.android_java_home')) ? "$home/bin/$program" : $program;
    }

    private function run(array $command, ?string $input = null, int $timeout = 120, array $environment = []): string
    {
        $process = Process::env([...$this->environment(), ...$environment])->timeout($timeout);
        $result = ($input === null ? $process : $process->input($input))->run($command);
        if (! $result->successful()) {
            throw new RuntimeException(basename($command[0]).' failed: '.trim(Str::limit($result->errorOutput() ?: $result->output(), 500)));
        }

        return $result->output();
    }

    private function setStatus(string $state, ?string $message): void
    {
        if ($state === 'building') {
            File::put($this->path('build.log'), '');
        }
        File::put($this->path('status.json'), json_encode(['state' => $state, 'message' => $message, 'time' => now()->toIso8601String()]));
    }

    private function json(string $name): ?array
    {
        return is_file($path = $this->path($name)) ? json_decode(file_get_contents($path), true) : null;
    }

    private function path(string $name): string
    {
        $directory = config('agent.storage').'/android';
        File::ensureDirectoryExists($directory, 0700);

        return "$directory/$name";
    }
}
