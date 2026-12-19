<x-filament-panels::page>
    @if ($error)
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="danger" heading="Active Directory is not available">
            <p class="mb-4 text-sm">{{ $error }}</p>
            <x-filament::button wire:click="reload">Try again</x-filament::button>
        </x-filament::section>
    @else
        <div class="grid items-start gap-6 lg:grid-cols-3 2xl:grid-cols-4">
            <x-filament::section compact class="lg:col-span-1">
                <ul role="tree" aria-label="Directory" class="max-h-[70vh] overflow-auto">
                    @include('filament.ad.node', ['node' => $tree])
                </ul>
            </x-filament::section>

            <x-filament::section compact class="min-w-0 lg:col-span-2 2xl:col-span-3">
                <div class="mb-4 flex flex-wrap items-center gap-3">
                    <nav class="flex min-h-6 w-full flex-wrap items-center gap-1 text-sm" aria-label="Location">
                        @if ($searching)
                            <span class="font-semibold">Search results in the whole domain</span>
                        @else
                            @foreach ($path as $step)
                                @unless ($loop->first)
                                    <x-filament::icon icon="heroicon-m-chevron-right" class="h-4 w-4 text-gray-400" />
                                @endunless
                                <button type="button" wire:click="select('{{ $step['guid'] }}')" @class(['hover:underline', 'font-semibold' => $loop->last])>{{ $step['name'] }}</button>
                            @endforeach
                        @endif
                    </nav>

                    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass" class="min-w-40 flex-1">
                        <x-filament::input type="search" wire:model.live.debounce.500ms="search" placeholder="Search the domain" aria-label="Search the domain" />
                    </x-filament::input.wrapper>

                    <x-filament::icon-button icon="heroicon-m-arrow-path" color="gray" label="Reload from the directory" wire:click="reload" />

                    @if (! $searching)
                        @if ($create = $this->createMenu())
                            <x-filament::dropdown placement="bottom-end" teleport>
                                <x-slot name="trigger">
                                    <x-filament::button icon="heroicon-m-plus">New</x-filament::button>
                                </x-slot>
                                <x-filament::dropdown.list>
                                    @foreach ($create as $action)
                                        <x-filament::dropdown.list.item
                                            :icon="$action->getIcon()"
                                            wire:click="mountAction('{{ $action->getName() }}', { guid: '{{ $current['guid'] }}' })"
                                            x-on:click="close"
                                        >
                                            {{ $action->getLabel() }}
                                        </x-filament::dropdown.list.item>
                                    @endforeach
                                </x-filament::dropdown.list>
                            </x-filament::dropdown>
                        @endif
                        <div wire:key="menu-current-{{ $current['guid'] }}">
                            @include('filament.ad.menu', ['item' => $current])
                        </div>
                    @endif
                </div>

                <div class="overflow-x-auto" wire:loading.class="opacity-50" wire:target="select, search, listPage, reload">
                    <table class="w-full text-start text-sm">
                        <thead class="border-b border-gray-200 text-gray-500 dark:border-white/10 dark:text-gray-400">
                            <tr>
                                <th class="px-2 py-2 text-start font-medium">Name</th>
                                <th class="px-2 py-2 text-start font-medium">Account</th>
                                <th class="px-2 py-2 text-start font-medium">Description</th>
                                <th class="w-10"><span class="sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @forelse ($items as $item)
                                <tr wire:key="item-{{ $item['guid'] }}" class="hover:bg-gray-50 dark:hover:bg-white/5">
                                    <td class="px-2 py-1.5">
                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            @include('filament.ad.icon')
                                            <button
                                                type="button"
                                                title="{{ $item['dn'] }}"
                                                class="text-start hover:underline"
                                                @if (in_array($item['type'], ['ou', 'container']))
                                                    wire:click="select('{{ $item['guid'] }}')"
                                                @else
                                                    wire:click="mountAction('details', { guid: '{{ $item['guid'] }}' })"
                                                @endif
                                            >{{ $item['name'] }}</button>
                                            @if ($item['disabled'])
                                                <x-filament::badge color="gray" class="shrink-0">Disabled</x-filament::badge>
                                            @endif
                                            @if ($item['locked'])
                                                <x-filament::badge color="danger" class="shrink-0">Locked</x-filament::badge>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-2 py-1.5 text-gray-500 dark:text-gray-400">{{ $item['account'] }}</td>
                                    <td class="px-2 py-1.5 text-gray-500 dark:text-gray-400">{{ $item['description'] }}</td>
                                    <td class="py-1.5 text-end">@include('filament.ad.menu')</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="px-2 py-8 text-center text-gray-500 dark:text-gray-400">
                                        {{ $searching ? 'Nothing matches the search.' : 'This container is empty.' }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 flex items-center justify-between text-sm text-gray-500 dark:text-gray-400">
                    <span>{{ $total }} {{ $total === 1 ? 'object' : 'objects' }}</span>
                    @if ($pages > 1)
                        <div class="flex items-center gap-2">
                            <x-filament::icon-button icon="heroicon-m-chevron-left" color="gray" label="Previous page" wire:click="$set('listPage', {{ $listPage - 1 }})" :disabled="$listPage <= 1" />
                            <span>{{ $listPage }} / {{ $pages }}</span>
                            <x-filament::icon-button icon="heroicon-m-chevron-right" color="gray" label="Next page" wire:click="$set('listPage', {{ $listPage + 1 }})" :disabled="$listPage >= $pages" />
                        </div>
                    @endif
                </div>
            </x-filament::section>
        </div>
    @endif
</x-filament-panels::page>
