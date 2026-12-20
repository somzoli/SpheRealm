<x-filament-panels::page>
    {{-- Filled by resources/js/agent.js --}}
    <spherealm-agent wire:ignore data-computer="{{ $record->name }}"></spherealm-agent>
    @vite('resources/js/agent.js')
</x-filament-panels::page>
