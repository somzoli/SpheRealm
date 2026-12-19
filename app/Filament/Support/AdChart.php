<?php

namespace App\Filament\Support;

use App\Services\ActiveDirectory;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;
use LdapRecord\LdapRecordException;

/**
 * Base of the Active Directory charts on the dashboard.
 *
 * HasWidgetShield belongs on the concrete widgets: it keeps the permission in a static
 * property, which all charts would share if it was used here.
 */
abstract class AdChart extends ChartWidget
{
    /** [light, dark] pairs, checked for contrast and color blindness on the panel background. */
    protected const TEAL = ['#0d9488', '#0ea594'];

    protected const BLUE = ['#257de0', '#338ced'];

    protected const ORANGE = ['#d9541a', '#e76624'];

    protected const GREEN = ['#0a9a20', '#0aac23'];

    protected const RED = ['#dc3c3d', '#dc3c3d'];

    protected const AMBER = ['#d97706', '#fbb315'];

    protected const GRAY = ['#8b8b94', '#83838c'];

    private const FAILED = 'ad.statistics.failed';

    protected ?string $maxHeight = '260px';

    /** The directory is read when the dashboard is opened, not continuously. */
    protected ?string $pollingInterval = null;

    private bool $unavailable = false;

    protected function getType(): string
    {
        return 'bar';
    }

    protected function statistics(string $key): array
    {
        // Every chart would wait for the timeout of an unreachable server.
        if (! ($this->unavailable = Cache::has(self::FAILED))) {
            try {
                return app(ActiveDirectory::class)->statistics()[$key];
            } catch (LdapRecordException $e) {
                report($e);
                Cache::put(self::FAILED, true, 30);
                $this->unavailable = true;
            }
        }

        return [];
    }

    public function getDescription(): ?string
    {
        $this->getCachedData();

        return $this->unavailable ? 'Active Directory is not reachable.' : $this->description;
    }

    /** @param  array<int, array{string, string}>  $colors  one pair for all bars, or one for each */
    protected function bars(array $counts, array $colors = [self::TEAL]): array
    {
        return [
            'labels' => array_map(strval(...), array_keys($counts)),
            'datasets' => [['label' => 'Count', 'data' => array_values($counts), 'colors' => $colors]],
        ];
    }

    /** @param  array<string, array<string, int>>  $series */
    protected function columns(array $series): array
    {
        $colors = ['Users' => self::BLUE, 'Computers' => self::ORANGE, 'Groups' => self::TEAL];

        return [
            'labels' => array_map(strval(...), array_keys(reset($series) ?: [])),
            'datasets' => collect($series)->map(fn (array $counts, string $name) => [
                'label' => $name,
                'data' => array_values($counts),
                'colors' => [$colors[$name]],
            ])->values()->all(),
        ];
    }

    private const COLOR = <<<'JS'
        (ctx) => {
            const colors = ctx.dataset?.colors ?? [['#888', '#888']]
            return colors[(ctx.dataIndex ?? 0) % colors.length][document.documentElement.classList.contains('dark') ? 1 : 0]
        }
        JS;

    /** Horizontal bars with their values in a column on the right. */
    protected function barOptions(): RawJs
    {
        $color = self::COLOR;

        return RawJs::make(<<<JS
            {
                indexAxis: 'y',
                borderWidth: 0,
                borderRadius: 4,
                maxBarThickness: 20,
                backgroundColor: {$color},
                interaction: { mode: 'index', axis: 'y', intersect: false },
                plugins: { legend: { display: false }, tooltip: { displayColors: false } },
                scales: {
                    x: { display: false, beginAtZero: true },
                    y: {
                        grid: { display: false },
                        // Chart.js would cut off labels wider than a quarter of the chart.
                        afterFit(scale) {
                            scale.ctx.save()
                            scale.ctx.font = '12px ' + scale.chart.options.font.family
                            const widths = scale.ticks.map((tick) => scale.ctx.measureText(tick.label).width)
                            scale.ctx.restore()
                            scale.width = Math.min(Math.max(0, ...widths) + 16, scale.chart.width / 2)
                        },
                        ticks: {
                            autoSkip: false,
                            callback(value) {
                                const label = this.getLabelForValue(value)
                                return label.length > 28 ? label.slice(0, 27) + '…' : label
                            },
                        },
                    },
                    values: {
                        axis: 'y',
                        type: 'category',
                        position: 'right',
                        offset: true,
                        grid: { display: false },
                        border: { display: false },
                        ticks: {
                            autoSkip: false,
                            font: { weight: 600 },
                            callback(value, index) {
                                return this.chart.data.datasets[0]?.data[index]?.toLocaleString() ?? ''
                            },
                        },
                    },
                },
            }
            JS);
    }

    protected function columnOptions(bool $stacked): RawJs
    {
        $color = self::COLOR;
        $stack = $stacked ? 'true' : 'false';

        return RawJs::make(<<<JS
            {
                // The border has the color of the background: a gap between stacked bars.
                borderWidth: {$stack} ? 1 : 0,
                borderSkipped: {$stack} ? false : 'start',
                borderColor: () => document.documentElement.classList.contains('dark') ? '#18181b' : '#ffffff',
                borderRadius: 4,
                maxBarThickness: 24,
                backgroundColor: {$color},
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { position: 'top', align: 'end', labels: { usePointStyle: true, pointStyle: 'rectRounded', boxHeight: 8 } },
                },
                scales: {
                    x: { stacked: {$stack} },
                    y: { stacked: {$stack}, beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 6 } },
                },
            }
            JS);
    }
}
