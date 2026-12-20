<?php

use App\Services\AgentPackages;
use App\Services\AndroidBuilder;
use App\Services\AppSettings;
use App\Services\Report;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('settings:clear {group : ldap, mail, log, remote or agent}', function (AppSettings $settings) {
    $group = $this->argument('group');
    if (! in_array($group, ['ldap', 'mail', 'log', 'remote', 'agent'])) {
        $this->error('Unknown group, use ldap, mail, log, remote or agent.');

        return 1;
    }
    $this->info($settings->clear($group).' stored settings removed, the values of .env are used again.');
})->purpose('Forget the settings of a group that were saved in the panel');

Artisan::command('remote:config', function () {
    $this->output->write(json_encode(config('remote')));
})->purpose('Print the remote access settings for the gateway (contains the key)');

Artisan::command('agents:update', function (AgentPackages $packages) {
    foreach ($packages->updateRuntimes() as $line) {
        $this->info($line);
    }
    $this->info('Agent '.$packages->agent()['version']);
})->purpose('Look for a new Python for the stored agents, and prepare the agent of this version');

Artisan::command('agents:android
        {--setup : install the Android SDK, and accept the licenses of Google}
        {--if-changed : only if the source changed since the last build, and nothing is missing}
        {--if-requested : only if it was asked for in the settings}
        {--new-key : replace a lost signing key; every phone has to install the app again}', function (AndroidBuilder $builder) {
    $say = fn (string $line) => $this->info($line);
    if ($this->option('setup')) {
        $this->line('The Android SDK is downloaded from Google, and its licenses (https://developer.android.com/studio/terms) are accepted.');
        if ($this->input->isInteractive() && ! $this->confirm('Do you accept the licenses of the Android SDK?')) {
            return 1;
        }
        try {
            $builder->setupSdk($say);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return 1;
        }
    }
    if ($this->option('if-requested') && ! $builder->isRequested()) {
        return 0;
    }
    if ($this->option('if-changed')) {
        if ($problems = $builder->problems()) {
            $this->warn('The Android app is not built: '.implode(' ', $problems));

            return 0; // does not stop an update of the panel
        }
        if (! $builder->needsBuild()) {
            $this->info('The Android app is up to date: '.$builder->built()['version']);

            return 0;
        }
    }
    try {
        $app = $builder->build($say, $this->option('new-key'));
    } catch (RuntimeException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info("Signing key: {$app['fingerprint']}");
    $this->warn('Back up '.$builder->keyPath().' and signing.json next to it: phones only install updates signed with this key.');
})->purpose('Build and sign the Android app of the agent on this server');

Artisan::command('report:send', function (Report $report) {
    $this->info($report->send());
})->purpose('Send the summary report to its recipients now');

Report::schedule(app(Schedule::class));

// Asked for in the settings. A build takes minutes, so it runs here and not in the page.
app(Schedule::class)->command('agents:android --if-requested')->everyMinute()->withoutOverlapping(120)->runInBackground();

if (config('agent.update_packages')) {
    // Not on the hour, when everybody asks GitHub.
    app(Schedule::class)->command('agents:update')->dailyAt('03:17')->withoutOverlapping(60);
}
