<?php

namespace App\Filament\Widgets;

use App\Filament\Support\AdChart;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Support\RawJs;
use Illuminate\Support\Carbon;

class AdObjectsCreated extends AdChart
{
    use HasWidgetShield;

    protected static ?int $sort = 1;

    protected ?string $heading = 'New AD objects';

    protected ?string $description = 'Created in the last 12 months and still present';

    protected function getData(): array
    {
        $data = $this->columns($this->statistics('created'));
        $data['labels'] = array_map(function (string $month) {
            $date = Carbon::parse("$month-01");

            // The second line is the year, where it begins.
            return $date->month === 1 ? [$date->format('M'), $date->format('Y')] : $date->format('M');
        }, $data['labels']);

        return $data;
    }

    protected function getOptions(): RawJs
    {
        return $this->columnOptions(stacked: true);
    }
}
