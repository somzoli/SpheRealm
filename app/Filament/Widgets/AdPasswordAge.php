<?php

namespace App\Filament\Widgets;

use App\Filament\Support\AdChart;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Support\RawJs;

class AdPasswordAge extends AdChart
{
    use HasWidgetShield;

    protected static ?int $sort = 4;

    protected ?string $heading = 'Password age';

    protected ?string $description = 'Enabled users by the time since their last password change';

    protected function getData(): array
    {
        return $this->bars($this->statistics('passwords'));
    }

    protected function getOptions(): RawJs
    {
        return $this->barOptions();
    }
}
