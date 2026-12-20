<?php

namespace App\Services;

use App\Mail\ReportMail;
use App\Models\AdOrganizationalUnits;
use App\Models\Client;
use App\Models\Settings;
use App\Models\SshKeys;
use App\Models\User;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Throwable;

/** Summary of everything the panel manages, sent by email. */
class Report
{
    private const SCHEDULER_SEEN = 'report.scheduler_seen';

    public function __construct(private readonly ActiveDirectory $ad, private readonly DnsZones $dns) {}

    /**
     * A part that cannot be read holds the reason, so the rest of the report is still useful.
     *
     * @return array<array{title: string, note?: string, rows: array<string, int>, error?: string}>
     */
    public function sections(): array
    {
        $this->ad->flush(); // the report shows the present, not the cached listings
        $sections = [$this->section('Panel', fn () => [
            'Users' => User::count(),
            ...Role::withCount('users')->orderBy('name')->get()
                ->mapWithKeys(fn (Role $role) => ["Users with the role $role->name" => $role->users_count]),
            'Computers' => Client::count(),
            ...Client::query()->selectRaw('type, count(*) as total')->groupBy('type')->orderBy('type')->pluck('total', 'type')
                ->mapWithKeys(fn ($total, $type) => ['Computers: '.(['linux' => 'Linux', 'windows' => 'Windows', 'macos' => 'MacOs'][$type] ?? 'Unknown') => $total]),
            'SSH keys' => SshKeys::count(),
        ])];

        $statistics = null;
        $directory = $this->section('Active Directory', function () use (&$statistics) {
            $statistics = $this->ad->statistics();

            return [
                'Users' => $statistics['totals']['Users'],
                'Groups' => $statistics['totals']['Groups'],
                'Computers' => $statistics['totals']['Computers'],
                'Organizational units' => AdOrganizationalUnits::count(),
            ];
        });
        array_unshift($sections, $directory);
        if ($statistics === null) {
            return $sections; // everything below comes from the directory too
        }

        $created = [];
        foreach ($statistics['created'] as $type => $months) {
            $created["$type this month"] = array_pop($months);
            $created["$type last month"] = array_pop($months);
        }

        return [
            ...$sections,
            ['title' => 'New objects', 'rows' => $created],
            ['title' => 'User accounts', 'rows' => $statistics['status']],
            ['title' => 'Last logon of users', 'note' => 'Without disabled accounts. Accurate to about two weeks.', 'rows' => $statistics['logons']['Users']],
            ['title' => 'Last logon of computers', 'note' => 'Without disabled accounts. Accurate to about two weeks.', 'rows' => $statistics['logons']['Computers']],
            ['title' => 'Age of passwords', 'note' => 'Without disabled accounts.', 'rows' => $statistics['passwords']],
            ['title' => 'Operating systems', 'rows' => $statistics['systems']],
            ['title' => 'Largest groups', 'note' => 'Direct members.', 'rows' => $statistics['groups']],
            [...$this->section('DNS records', fn () => collect($this->dns->zones())
                ->mapWithKeys(fn (array $zone) => [$zone['name'] => count($this->dns->records($zone['guid']))])->all()), 'note' => 'Records in each zone.'],
        ];
    }

    private function section(string $title, Closure $rows): array
    {
        try {
            return ['title' => $title, 'rows' => $rows()];
        } catch (Throwable $e) {
            report($e);

            return ['title' => $title, 'rows' => [], 'error' => 'Not available: '.ActiveDirectory::explain($e)];
        }
    }

    /** Send the report to everybody on the list. Each gets an own email, so they do not see each other. */
    public function send(): string
    {
        $recipients = config('report.recipients') ?: throw new RuntimeException('The report has no recipients.');
        $sections = $this->sections();
        $failed = [];
        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient)->send(new ReportMail($sections));
            } catch (Throwable $e) {
                report($e);
                $failed[$recipient] = "$recipient: {$e->getMessage()}";
            }
        }

        $sent = array_diff($recipients, array_keys($failed));
        $result = now(config('report.timezone'))->format('Y-m-d H:i').($sent ? ', sent to '.implode(', ', $sent) : '')
            .($failed ? ', failed for '.implode(', ', array_keys($failed)) : '');
        Settings::updateOrCreate(['option' => 'report_last'], ['value' => $result]);
        if ($failed) {
            throw new RuntimeException(implode("\n", $failed));
        }

        return config('mail.default') === 'log' ? 'Written to the log, not sent (see the Email tab).' : 'Sent to '.implode(', ', $sent).'.';
    }

    // -------------------------------------------------------------- Schedule

    /** Called by the console, with the saved settings. */
    public static function schedule(Schedule $schedule): ?Event
    {
        $schedule->call(fn () => Cache::put(self::SCHEDULER_SEEN, true, 300))->everyMinute();

        if (! config('report.enabled') || ! config('report.recipients')) {
            return null;
        }
        $event = $schedule->command('report:send')->timezone(config('report.timezone'))->withoutOverlapping(60);
        $time = config('report.time');

        return match (config('report.frequency')) {
            'daily' => $event->dailyAt($time),
            'monthly' => $event->monthlyOn((int) config('report.monthday'), $time),
            default => $event->weeklyOn((int) config('report.weekday'), $time),
        };
    }

    /** Whether the scheduler (spherealm-scheduler.service) has run in the last minutes. */
    public static function isSchedulerRunning(): bool
    {
        return Cache::has(self::SCHEDULER_SEEN);
    }
}
