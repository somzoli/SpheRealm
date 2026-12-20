<x-filament-panels::page>
    {{-- Filled by resources/js/agent.js --}}
    <spherealm-agent wire:ignore data-computer="{{ $record->name }}" data-mobile="{{ (int) $record->agent->isMobile() }}"></spherealm-agent>
    @vite('resources/js/agent.js')
</x-filament-panels::page>
