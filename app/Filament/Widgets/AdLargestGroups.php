<?php

namespace App\Filament\Widgets;

use App\Filament\Support\AdChart;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Support\RawJs;

class AdLargestGroups extends AdChart
{
    use HasWidgetShield;

    protected static ?int $sort = 6;

    protected ?string $heading = 'Largest AD groups';

    protected ?string $description = 'Direct members, without primary group membership';

    protected function getData(): array
    {
        return $this->bars($this->statistics('groups'));
    }

    protected function getOptions(): RawJs
    {
        return $this->barOptions();
    }
}
