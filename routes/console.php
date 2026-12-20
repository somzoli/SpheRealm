<?php

use App\Services\AppSettings;
use App\Services\Report;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('settings:clear {group : ldap, mail, log or remote}', function (AppSettings $settings) {
    $group = $this->argument('group');
    if (! in_array($group, ['ldap', 'mail', 'log', 'remote'])) {
        $this->error('Unknown group, use ldap, mail, log or remote.');

        return 1;
    }
    $this->info($settings->clear($group).' stored settings removed, the values of .env are used again.');
})->purpose('Forget the settings of a group that were saved in the panel');

Artisan::command('remote:config', function () {
    $this->output->write(json_encode(config('remote')));
})->purpose('Print the remote access settings for the gateway (contains the key)');


Artisan::command('report:send', function (Report $report) {
    $this->info($report->send());
})->purpose('Send the summary report to its recipients now');

Report::schedule(app(Schedule::class));
