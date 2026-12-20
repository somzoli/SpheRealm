<?php

namespace App\Services;

use App\Models\Settings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Settings of the panel that replace values of the configuration.
 *
 * A stored option wins over the configuration (and so over .env); an option that was
 * never saved keeps the value of the configuration. Secrets are stored encrypted.
 */
class AppSettings
{
    /** Option => type and configuration keys. "*" stands for every key at that level. */
    private const CONFIG = [
        'ldap_hosts' => ['list', ['ldap.connections.*.hosts']],
        'ldap_port' => ['int', ['ldap.connections.*.port']],
        'ldap_ssl' => ['bool', ['ldap.connections.*.use_ssl']],
        'ldap_tls' => ['bool', ['ldap.connections.*.use_tls']],
        'ldap_sasl' => ['bool', ['ldap.connections.*.use_sasl']],
        'ldap_timeout' => ['int', ['ldap.connections.*.timeout']],
        'ldap_base_dn' => ['string', ['ldap.connections.*.base_dn']],
        'ldap_username' => ['string', ['ldap.connections.*.username']],
        'ldap_password' => ['secret', ['ldap.connections.*.password']],
        'ldap_cache_ttl' => ['int', ['ldap.cache.ttl']],

        'mail_mailer' => ['string', ['mail.default']],
        'mail_host' => ['string', ['mail.mailers.smtp.host']],
        'mail_port' => ['int', ['mail.mailers.smtp.port']],
        'mail_scheme' => ['string', ['mail.mailers.smtp.scheme']],
        'mail_verify_peer' => ['bool', ['mail.mailers.smtp.verify_peer']],
        'mail_username' => ['string', ['mail.mailers.smtp.username']],
        'mail_password' => ['secret', ['mail.mailers.smtp.password']],
        'mail_from_address' => ['string', ['mail.from.address']],
        'mail_from_name' => ['string', ['mail.from.name']],

        'log_level' => ['string', ['logging.channels.*.level', 'ldap.logging.level']],
        'log_channel' => ['string', ['logging.default', 'ldap.logging.channel']],
        'log_days' => ['int', ['logging.channels.daily.days']],
        'log_ldap' => ['bool', ['ldap.logging.enabled']],

        'remote_key' => ['secret', ['remote.key']],
        'remote_url' => ['string', ['remote.url']],
        'remote_gateway_host' => ['string', ['remote.gateway_host']],
        'remote_gateway_port' => ['int', ['remote.gateway_port']],
        'remote_guacd_host' => ['string', ['remote.guacd_host']],
        'remote_guacd_port' => ['int', ['remote.guacd_port']],
        'remote_tunnel_host' => ['string', ['remote.tunnel_host']],
        'remote_connect_timeout' => ['int', ['remote.connect_timeout']],
        'remote_rdp_keyboard' => ['string', ['remote.rdp_keyboard']],
        'remote_rdp_ignore_certificate' => ['bool', ['remote.rdp_ignore_certificate']],

        'agent_url' => ['string', ['agent.url']],
        'agent_ca' => ['string', ['agent.ca']],
        'agent_notice' => ['string', ['agent.notice']],
        'agent_python' => ['string', ['agent.python']],
        'agent_update_packages' => ['bool', ['agent.update_packages']],
        'agent_update_clients' => ['bool', ['agent.update_clients']],

        'report_enabled' => ['bool', ['report.enabled']],
        'report_recipients' => ['list', ['report.recipients']],
        'report_frequency' => ['string', ['report.frequency']],
        'report_weekday' => ['int', ['report.weekday']],
        'report_monthday' => ['int', ['report.monthday']],
        'report_time' => ['string', ['report.time']],
        'report_timezone' => ['string', ['report.timezone']],
    ];

    /** Options read from the table where they are needed. */
    private const PLAIN = ['ldap_admin_users', 'ldap_servers', 'dns_server'];

    /** Put the stored settings into the configuration. Without a usable database nothing changes. */
    public function load(): void
    {
        try {
            $rows = $this->table()->whereIn('option', array_keys(self::CONFIG))->pluck('value', 'option')->all();
        } catch (PDOException) {
            return; // not migrated yet, or the database is down
        }

        $values = [];
        foreach ($rows as $option => $value) {
            try {
                $values[$option] = $this->isSecret($option) && filled($value) ? Crypt::decryptString($value) : $value;
            } catch (DecryptException $e) {
                report($e); // APP_KEY was changed: the secret has to be entered again
            }
        }
        $this->apply($values);
    }

    /** Use these values for the rest of the request. */
    public function apply(array $values): void
    {
        foreach (array_intersect_key($values, self::CONFIG) as $option => $value) {
            [$type, $keys] = self::CONFIG[$option];
            $value = match ($type) {
                'int' => (int) $value,
                'bool' => (bool) $value,
                'list' => is_array($value) ? array_values($value) : array_values(array_filter(explode(',', (string) $value))),
                default => filled($value) ? (string) $value : null,
            };
            foreach ($keys as $key) {
                foreach ($this->expand($key) as $path) {
                    config([$path => $value]);
                }
            }
        }
        if (isset($values['mail_host'])) {
            config(['mail.mailers.smtp.url' => null]); // would win over the host
        }
    }

    /** Values in use, without the secrets. */
    public function current(): array
    {
        $values = array_fill_keys(self::PLAIN, null);
        foreach (self::CONFIG as $option => [$type]) {
            if ($type !== 'secret') {
                $values[$option] = $this->configured($option);
            }
        }

        return [...$values, ...$this->table()->whereIn('option', self::PLAIN)->pluck('value', 'option')->all()];
    }

    public function hasSecret(string $option): bool
    {
        return filled($this->configured($option));
    }

    /**
     * Replace empty secrets with the ones in use: a form does not get to know them.
     * The password of a mail server without username is dropped.
     */
    public function complete(array $values): array
    {
        $values = Arr::only($values, [...array_keys(self::CONFIG), ...self::PLAIN]);
        foreach (array_keys($values) as $option) {
            if ($this->isSecret($option) && blank($values[$option])) {
                $values[$option] = $this->configured($option);
            }
        }
        if (array_key_exists('mail_username', $values) && blank($values['mail_username'])) {
            $values['mail_password'] = null;
        }

        return $values;
    }

    /** Store the values and use them at once. Returns the options that changed. */
    public function save(array $values): array
    {
        $values = $this->complete($values);
        $before = $this->current();
        $changed = [];

        DB::transaction(function () use ($values, $before, &$changed) {
            foreach ($values as $option => $value) {
                $old = $this->isSecret($option) ? $this->configured($option) : $before[$option];
                if ($this->toText($old) !== $this->toText($value)) {
                    $changed[] = $option;
                }
                $text = $this->toText($value);
                Settings::updateOrCreate(['option' => $option], [
                    'value' => $this->isSecret($option) && $text !== null ? Crypt::encryptString($text) : $text,
                ]);
            }
        });
        $this->apply($values);

        return $changed;
    }

    /** Go back to the values of .env for the options that start with the prefix. */
    public function clear(string $prefix): int
    {
        $options = array_filter(array_keys(self::CONFIG), fn (string $option) => str_starts_with($option, $prefix.'_'));

        return $this->table()->whereIn('option', $options)->delete();
    }

    private function table(): Builder
    {
        // Runs before the providers are booted, when models are not usable yet.
        return DB::table('settings');
    }

    private function isSecret(string $option): bool
    {
        return (self::CONFIG[$option][0] ?? null) === 'secret';
    }

    private function configured(string $option): mixed
    {
        $value = config($this->expand(self::CONFIG[$option][1][0])[0]);

        return self::CONFIG[$option][0] === 'bool' ? (bool) $value : $value;
    }

    private function toText(mixed $value): ?string
    {
        return match (true) {
            is_array($value) => implode(',', $value),
            is_bool($value) => $value ? '1' : '0',
            default => filled($value) ? (string) $value : null,
        };
    }

    /** @return array<string> */
    private function expand(string $key): array
    {
        if (! str_contains($key, '*')) {
            return [$key];
        }
        [$parent, $child] = explode('.*.', $key);
        // A level is only set where the configuration has one: the null channel has none.
        $names = array_keys(array_filter(config($parent), fn ($item) => is_array($item) && array_key_exists($child, $item)));

        return array_map(fn ($name) => "$parent.$name.$child", $names);
    }
}
