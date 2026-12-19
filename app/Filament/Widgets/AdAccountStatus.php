<?php

namespace App\Filament\Widgets;

use App\Filament\Support\AdChart;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Support\RawJs;

class AdAccountStatus extends AdChart
{
    use HasWidgetShield;

    protected static ?int $sort = 3;

    protected ?string $heading = 'AD user accounts';

    protected ?string $description = 'Users by account status';

    protected function getData(): array
    {
        // In the order of the statuses: active, locked, expired, disabled.
        return $this->bars($this->statistics('status'), [self::GREEN, self::RED, self::AMBER, self::GRAY]);
    }

    protected function getOptions(): RawJs
    {
        return $this->barOptions();
    }
}
