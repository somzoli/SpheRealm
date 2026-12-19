@php
    $icon = match ($item['type']) {
        'domain' => 'heroicon-s-globe-alt',
        'ou' => 'heroicon-s-building-library',
        'container' => 'heroicon-s-folder',
        'user' => 'heroicon-s-user',
        'group' => 'heroicon-s-user-group',
        'computer' => 'heroicon-s-computer-desktop',
        'contact' => 'heroicon-s-identification',
        default => 'heroicon-s-cube',
    };
    $muted = $item['disabled'] || in_array($item['type'], ['container', 'other']);
@endphp
<x-filament::icon
    :icon="$icon"
    @class(['h-5 w-5 shrink-0', 'text-gray-400 dark:text-gray-500' => $muted, 'text-primary-600 dark:text-primary-400' => ! $muted])
/>
