<?php

namespace App\Filament\Widgets;

use App\Models\User;
use App\Models\AdUsers;
use App\Models\AdGroups;
use App\Models\AdOrganizationalUnits;
use App\Models\Client;
use App\Models\SshKeys;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use App\Models;

class Stats extends BaseWidget
{
    use HasWidgetShield;
    
    protected ?string $heading = 'Statistics';

    protected function getStats(): array
    {
        $users = User::query()->count();
        $adusers = AdUsers::query()->count();
        $adgroups = AdGroups::query()->count();
        $adous = AdOrganizationalUnits::query()->count();
        $computers = Client::query()->count();
        $sshkeys = SshKeys::query()->count();

        return [
            Stat::make('Number Of Local Users', $users),
            Stat::make('Number Of AD groups', $adgroups),
            Stat::make('Number Of AD users', $adusers),
            Stat::make('Number Of AD Organizational Units', $adous),
            Stat::make('Number Of AD Computers', $computers),
            Stat::make('Number Of SSH keys', $sshkeys),
        ];
    }
}
