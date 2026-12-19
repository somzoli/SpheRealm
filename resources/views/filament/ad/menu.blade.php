{{-- Dropdown with the operations of one object. --}}
<x-filament::dropdown placement="bottom-end" teleport>
    <x-slot name="trigger">
        <x-filament::icon-button icon="heroicon-m-ellipsis-vertical" color="gray" :label="'Actions for ' . $item['name']" />
    </x-slot>

    <x-filament::dropdown.list>
        @foreach ($this->menu($item) as $action)
            <x-filament::dropdown.list.item
                :icon="$action->getIcon()"
                :color="$action->getColor() ?? 'gray'"
                wire:click="mountAction('{{ $action->getName() }}', { guid: '{{ $item['guid'] }}' })"
                x-on:click="close"
            >
                {{ $action->getLabel() }}
            </x-filament::dropdown.list.item>
        @endforeach
    </x-filament::dropdown.list>
</x-filament::dropdown>
