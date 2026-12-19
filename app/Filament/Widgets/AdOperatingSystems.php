<?php

namespace App\Filament\Widgets;

use App\Filament\Support\AdChart;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Support\RawJs;

class AdOperatingSystems extends AdChart
{
    use HasWidgetShield;

    protected static ?int $sort = 5;

    protected ?string $heading = 'Operating systems';

    protected ?string $description = 'Domain computers by operating system';

    protected function getData(): array
    {
        return $this->bars($this->statistics('systems'));
    }

    protected function getOptions(): RawJs
    {
        return $this->barOptions();
    }
}
