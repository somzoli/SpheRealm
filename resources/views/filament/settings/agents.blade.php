@php($service = app(\App\Services\Agents::class))

@if ($agents->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No device has an agent yet. Download the installer for a computer and start it there, or connect an Android phone.</p>
@else
    {{-- Follow a running update. --}}
    <div class="max-h-96 overflow-auto" @if ($agents->contains(fn ($agent) => ! $agent->isMobile() && $service->isOnline($agent) && ! $service->isCurrent($agent))) wire:poll.10s.visible @endif>
        <table class="w-full text-start text-sm">
            <thead class="text-gray-500 dark:text-gray-400">
                <tr>
                    @foreach (['Device', 'State', 'Version', ''] as $heading)
                        <th class="py-2 pe-4 text-start font-medium">{{ $heading }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                @foreach ($agents as $agent)
                    @php([$online, $current] = [$service->isOnline($agent), $service->isCurrent($agent)])
                    <tr wire:key="agent-{{ $agent->id }}">
                        <td class="py-2 pe-4">
                            <div class="font-medium text-gray-950 dark:text-white">{{ $agent->client->name }}</div>
                            <div class="text-gray-500 dark:text-gray-400">{{ $agent->os }}</div>
                        </td>
                        <td class="py-2 pe-4">
                            <x-filament::badge :color="$online ? 'success' : 'gray'" class="w-fit">{{ $online ? 'Connected' : 'Offline' }}</x-filament::badge>
                            @unless ($online)
                                <div class="mt-1 text-gray-500 dark:text-gray-400">{{ $agent->seen_at?->diffForHumans() ?? 'Never connected' }}</div>
                            @endunless
                        </td>
                        <td class="py-2 pe-4">
                            <div>{{ $agent->version ?? '?' }}</div>
                            <div class="text-gray-500 dark:text-gray-400">{{ $agent->isMobile() ? ($current ? 'App' : 'App, install the new version on the device') : 'Python '.($agent->python ?? '?') }}</div>
                            @if ($agent->problem)
                                <div class="text-danger-600 dark:text-danger-400">{{ $agent->problem }}</div>
                            @endif
                        </td>
                        <td class="py-2">
                            <div class="flex items-center justify-end gap-4">
                                @if (! $current && ! $agent->isMobile() && \App\Filament\Support\AdActions::canManage())
                                    <x-filament::link tag="button" icon="heroicon-o-arrow-up-circle" wire:click="updateAgent('{{ $agent->id }}')">Update</x-filament::link>
                                @endif
                                {{ ($this->removeAgentAction)(['agent' => $agent->id]) }}
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
