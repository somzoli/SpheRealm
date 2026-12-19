<x-filament-panels::page>
    @if ($error)
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="danger" heading="DNS data is not available">
            <p class="mb-4 text-sm">{{ $error }}</p>
            <x-filament::button wire:click="reload">Try again</x-filament::button>
        </x-filament::section>
    @elseif (! $current)
        <x-filament::section icon="heroicon-o-globe-alt" heading="No DNS zones">
            <p class="text-sm">The directory has no DNS zones that the LDAP account can read.</p>
        </x-filament::section>
    @else
        <div class="grid items-start gap-6 lg:grid-cols-3 xl:grid-cols-4">
            <x-filament::section compact class="lg:col-span-1">
                <nav class="max-h-[70vh] space-y-4 overflow-auto" aria-label="Zones">
                    @foreach ($groups as $label => $zones)
                        <div>
                            <h3 class="mb-1 px-2 text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</h3>
                            <ul>
                                @foreach ($zones as $zone)
                                    @php($active = $zone['guid'] === $current['guid'])
                                    <li wire:key="zone-{{ $zone['guid'] }}">
                                        <button
                                            type="button"
                                            wire:click="openZone('{{ $zone['guid'] }}')"
                                            title="{{ $zone['name'] }}"
                                            @if ($active) aria-current="true" @endif
                                            @class([
                                                'flex w-full min-w-0 items-center gap-2 rounded-lg px-2 py-1.5 text-start text-sm',
                                                'bg-gray-100 font-semibold dark:bg-white/10' => $active,
                                                'hover:bg-gray-50 dark:hover:bg-white/5' => ! $active,
                                            ])
                                        >
                                            <x-filament::icon
                                                :icon="$zone['reverse'] ? 'heroicon-s-arrow-uturn-left' : 'heroicon-s-globe-alt'"
                                                @class(['h-5 w-5 shrink-0', 'text-primary-600 dark:text-primary-400' => $zone['editable'], 'text-gray-400 dark:text-gray-500' => ! $zone['editable']])
                                            />
                                            <span class="truncate">{{ $zone['name'] }}</span>
                                            @unless ($zone['editable'])
                                                <x-filament::badge color="gray" class="ms-auto shrink-0">{{ $zone['type'] }}</x-filament::badge>
                                            @endunless
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </nav>
            </x-filament::section>

            <div class="min-w-0 lg:col-span-2 xl:col-span-3">
                {{ $this->table }}
            </div>
        </div>
    @endif
</x-filament-panels::page>
