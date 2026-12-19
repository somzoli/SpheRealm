<?php

namespace App\Filament\Widgets;

use App\Filament\Support\AdChart;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Support\RawJs;

class AdLogonActivity extends AdChart
{
    use HasWidgetShield;

    protected static ?int $sort = 2;

    protected ?string $heading = 'Last logon';

    protected ?string $description = 'Enabled accounts, accurate to about 14 days';

    protected function getData(): array
    {
        return $this->columns($this->statistics('logons'));
    }

    protected function getOptions(): RawJs
    {
        return $this->columnOptions(stacked: false);
    }
}
