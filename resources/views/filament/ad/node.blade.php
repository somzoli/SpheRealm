@php
    $open = $this->expanded[$node['guid']] ?? false;
    $active = $node['guid'] === $current['guid'] && ! $searching;
@endphp
<li role="treeitem" wire:key="node-{{ $node['guid'] }}" aria-selected="{{ $active ? 'true' : 'false' }}" @if ($node['children']) aria-expanded="{{ $open ? 'true' : 'false' }}" @endif>
    <div @class([
        'flex items-center gap-1 rounded-lg pe-1',
        'bg-gray-100 dark:bg-white/10' => $active,
        'hover:bg-gray-50 dark:hover:bg-white/5' => ! $active,
    ])>
        @if ($node['children'])
            <button type="button" wire:click="toggle('{{ $node['guid'] }}')" class="p-1" aria-label="{{ $open ? 'Collapse' : 'Expand' }} {{ $node['name'] }}">
                <x-filament::icon
                    icon="heroicon-m-chevron-right"
                    @class(['h-4 w-4 text-gray-400 transition', 'rotate-90' => $open])
                />
            </button>
        @else
            <span class="w-6 shrink-0"></span>
        @endif
        <button
            type="button"
            wire:click="select('{{ $node['guid'] }}')"
            title="{{ $node['dn'] }}"
            @class(['flex min-w-0 flex-1 items-center gap-2 py-1.5 text-start text-sm', 'font-semibold' => $active])
        >
            @include('filament.ad.icon', ['item' => $node])
            <span class="truncate">{{ $node['name'] }}</span>
        </button>
    </div>
    @if ($open && $node['children'])
        <ul role="group" class="ms-3 border-s border-gray-200 ps-1 dark:border-white/10">
            @foreach ($node['children'] as $child)
                @include('filament.ad.node', ['node' => $child])
            @endforeach
        </ul>
    @endif
</li>
