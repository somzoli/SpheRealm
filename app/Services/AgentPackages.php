<?php

namespace App\Services;

use App\Models\Agent;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PharData;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use ZipArchive;

/**
 * The agent programs stored on the server: the agent itself, built from its source in agent/, and
 * a Python for every system. Installers and updates of the computers are made of these.
 */
class AgentPackages
{
    /** Target => label, and name of the system in the releases of Python. */
    public const TARGETS = [
        'windows-x86_64' => ['Windows (64-bit)', 'x86_64-pc-windows-msvc'],
        'linux-x86_64' => ['Linux (x86-64)', 'x86_64-unknown-linux-gnu'],
        'linux-aarch64' => ['Linux (ARM64)', 'aarch64-unknown-linux-gnu'],
        'macos-aarch64' => ['macOS (Apple silicon)', 'aarch64-apple-darwin'],
        'macos-x86_64' => ['macOS (Intel)', 'x86_64-apple-darwin'],
    ];

    /** Has an app of its own (android/) instead of a Python. */
    public const ANDROID = 'android';

    public const PYTHONS = ['3.12', '3.13', '3.14'];

    private ?array $agent = null;

    /** @return array<string, string> */
    public static function labels(): array
    {
        return array_map(fn (array $target) => $target[0], self::TARGETS);
    }

    /**
     * The agent of this panel. Its version contains a hash of the source, so every change of the
     * program is an update.
     *
     * @return array{version: string, file: string, sha256: string}
     */
    public function agent(): array
    {
        if ($this->agent) {
            return $this->agent;
        }
        $files = [];
        foreach (Finder::create()->files()->in(config('agent.source'))->exclude('__pycache__')->sortByName() as $file) {
            $files[str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
        }
        $hash = hash_init('sha256');
        foreach ($files as $name => $content) {
            hash_update($hash, $name."\0".strlen($content)."\0".$content);
        }
        $version = trim($files['VERSION']).'+'.substr(hash_final($hash), 0, 8);
        $path = $this->path("agent-$version.tar.gz");
        if (! is_file($path)) {
            $this->build($path, $files);
        }

        return $this->agent = ['version' => $version, 'file' => $path, 'sha256' => hash_file('sha256', $path)];
    }

    /** The app for Android: the one built on this server, or one copied here by hand. */
    public function android(): array
    {
        $file = config('agent.android_app');
        $built = app(AndroidBuilder::class)->built();

        return [
            'version' => $built['version'] ?? trim(file_get_contents(config('agent.android_source').'/VERSION')),
            'file' => is_file($file) ? $file : null,
        ];
    }

    /** @return array{version: string, file: string, sha256: string} | null */
    public function python(string $target): ?array
    {
        $runtime = $this->manifest()[$target] ?? null;

        return $runtime && is_file($path = $this->path($runtime['file'])) ? [...$runtime, 'file' => $path] : null;
    }

    /**
     * Get the newest Python of the chosen series. Without targets the ones that are stored already,
     * or used by a computer, are brought up to date.
     *
     * @return array<string> what happened
     */
    public function updateRuntimes(?array $targets = null): array
    {
        $targets ??= array_unique([...array_keys($this->manifest()), ...Agent::distinct()->pluck('target')]);
        $targets = array_intersect($targets, array_keys(self::TARGETS));
        if (! $targets) {
            return ['No Python is stored yet, it is downloaded with the first installer.'];
        }
        $release = Http::timeout(30)->acceptJson()->withUserAgent('SpheRealm')->get(config('agent.python_releases'))->throw()->json('assets') ?? [];

        return array_map(fn (string $target) => self::TARGETS[$target][0].': '.$this->updateRuntime($target, $release), array_values($targets));
    }

    private function updateRuntime(string $target, array $assets): string
    {
        $series = config('agent.python');
        $pattern = '/^cpython-('.preg_quote($series).'\.\d+\+\d+)-'.preg_quote(self::TARGETS[$target][1]).'-install_only_stripped\.tar\.gz$/';
        $asset = Arr::first($assets, fn (array $asset) => preg_match($pattern, $asset['name']));
        if (! $asset) {
            throw new RuntimeException("There is no Python $series for ".self::TARGETS[$target][0].' in the latest release.');
        }
        preg_match($pattern, $asset['name'], $match);
        $version = $match[1];
        $old = $this->python($target);
        if ($old && $old['version'] === $version) {
            return "Python $version is the newest";
        }
        if (! preg_match('/^sha256:([0-9a-f]{64})$/', $asset['digest'] ?? '', $digest)) {
            throw new RuntimeException("The release does not tell the checksum of {$asset['name']}.");
        }

        $file = "python-$target-$version.tar.gz";
        $temporary = $this->path('download-'.Str::random(16));
        try {
            Http::timeout(600)->withUserAgent('SpheRealm')
                ->withOptions(['sink' => $temporary, 'allow_redirects' => ['protocols' => ['https']]])
                ->get($asset['browser_download_url'])->throw();
            if (! hash_equals($digest[1], hash_file('sha256', $temporary))) {
                throw new RuntimeException("The checksum of {$asset['name']} is wrong.");
            }
            rename($temporary, $this->path($file));
        } finally {
            File::delete($temporary);
        }
        $this->changeManifest($target, ['version' => $version, 'file' => $file, 'sha256' => $digest[1]]);
        if ($old) {
            File::delete($old['file']);
        }

        return $old ? "Python {$old['version']} was replaced with $version" : "Python $version was downloaded";
    }

    /**
     * The installer for a system, in a temporary file.
     *
     * @param  array<string, mixed>  $config  what the installer has to know about the panel
     * @return array{0: string, 1: string} path and name for the download
     */
    public function installer(string $target, array $config): array
    {
        $agent = $this->agent();
        $python = $this->python($target) ?? throw new RuntimeException('The Python for this system is not downloaded yet.');
        $windows = str_starts_with($target, 'windows');
        $source = config('agent.source').'/install/';

        $texts = [
            'config.json' => json_encode([...$config, 'target' => $target], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'versions' => "{$agent['version']} {$python['version']}\n",
            'target' => "$target\n",
        ];
        foreach (['README.txt', ...($windows ? ['install.cmd', 'install.ps1'] : ['install.sh'])] as $name) {
            $texts[$name] = file_get_contents($source.$name);
        }
        $files = ['agent.tar.gz' => $agent['file'], 'python.tar.gz' => $python['file']];

        // Temporary files of the panel user: the package contains the enrollment token.
        $path = tempnam(sys_get_temp_dir(), 'agent');
        unlink($path);
        $path .= $windows ? '.zip' : '.tar';
        touch($path);
        chmod($path, 0600);
        if ($windows) {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            foreach ($texts as $name => $text) {
                $zip->addFromString("spherealm-agent/$name", $text);
            }
            foreach ($files as $name => $file) {
                $zip->addFile($file, "spherealm-agent/$name");
                $zip->setCompressionName("spherealm-agent/$name", ZipArchive::CM_STORE); // is compressed already
            }
            if (! $zip->close()) {
                throw new RuntimeException('The installer cannot be written.');
            }
        } else {
            unlink($path); // PharData only creates new archives
            $mask = umask(0077);
            try {
                $tar = new PharData($path);
                foreach ($texts as $name => $text) {
                    $this->put($tar, "spherealm-agent/$name", $text);
                }
                foreach ($files as $name => $file) {
                    $tar->addFile($file, "spherealm-agent/$name");
                }
                unset($tar);
            } finally {
                umask($mask);
            }
        }

        return [$path, "spherealm-agent-$target".($windows ? '.zip' : '.tar')];
    }

    /** @param  array<string, string>  $files */
    private function build(string $path, array $files): void
    {
        $temporary = $this->path('build-'.Str::random(16).'.tar');
        $tar = new PharData($temporary);
        foreach ($files as $name => $content) {
            $this->put($tar, $name, $content);
        }
        unset($tar);
        file_put_contents("$temporary.gz", gzencode(file_get_contents($temporary), 9));
        rename("$temporary.gz", $path);
        unlink($temporary);
        foreach (File::glob($this->path('agent-*.tar.gz')) as $old) {
            if ($old !== $path) {
                File::delete($old);
            }
        }
    }

    private function put(PharData $tar, string $name, string $content): void
    {
        $tar->addFromString($name, $content);
        $tar[$name]->chmod(0644); // would be writable for everybody
    }

    private function path(string $name): string
    {
        File::ensureDirectoryExists(config('agent.storage'));

        return config('agent.storage').'/'.$name;
    }

    /** @return array<string, array{version: string, file: string, sha256: string}> */
    private function manifest(): array
    {
        $path = $this->path('python.json');

        return is_file($path) ? json_decode(file_get_contents($path), true) ?? [] : [];
    }

    private function changeManifest(string $target, array $runtime): void
    {
        $lock = fopen($this->path('python.lock'), 'c');
        flock($lock, LOCK_EX);
        File::replace($this->path('python.json'), json_encode([...$this->manifest(), $target => $runtime], JSON_PRETTY_PRINT));
        fclose($lock);
    }
}
