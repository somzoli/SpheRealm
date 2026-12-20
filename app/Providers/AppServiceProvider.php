<?php

namespace App\Providers;

use App\Services\AppSettings;
use Illuminate\Support\ServiceProvider;
use Illuminate\Database\Eloquent\Model;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Before the providers boot, because the LDAP connections and loggers are created then.
        $this->app->booting(function () {
            // Tests that write to a directory must never reach the one of the panel, and
            // config:cache must not write the stored secrets into a file.
            if (! $this->app->runningUnitTests() && ! $this->app->runningConsoleCommand('config:cache', 'optimize')) {
                $this->app->make(AppSettings::class)->load();
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::unguard();
    }
}
