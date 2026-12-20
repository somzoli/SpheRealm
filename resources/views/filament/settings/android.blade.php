@php($busy = in_array($status['state'] ?? null, ['queued', 'building']))
<div class="space-y-3 text-sm" @if ($busy) wire:poll.5s.visible @endif>
    <dl class="grid grid-cols-[max-content_1fr] gap-x-6 gap-y-2">
        <dt class="text-gray-500 dark:text-gray-400">App</dt>
        <dd>
            @if ($built)
                {{ $built['version'] }}, built {{ \Illuminate\Support\Carbon::parse($built['built'])->diffForHumans() }}
                @if ($built['version'] !== $source)
                    <span class="text-warning-600 dark:text-warning-400">· the source changed, build it again</span>
                @endif
            @else
                Not built yet
            @endif
        </dd>
        <dt class="text-gray-500 dark:text-gray-400">Signing key</dt>
        <dd>
            @if ($key)
                Created {{ \Illuminate\Support\Carbon::parse($key['created'])->toDateString() }}
                <div class="break-all font-mono text-xs text-gray-500 dark:text-gray-400">SHA-256 {{ $key['fingerprint'] }}</div>
            @else
                Made at the first build
            @endif
        </dd>
        @if ($status)
            <dt class="text-gray-500 dark:text-gray-400">Last build</dt>
            <dd @class(['text-danger-600 dark:text-danger-400' => $status['state'] === 'failed'])>
                {{ ['queued' => 'Waiting', 'building' => 'Building…', 'done' => 'Done', 'failed' => 'Failed'][$status['state']] ?? $status['state'] }}:
                {{ $status['message'] }}
                @if ($status['state'] === 'queued' && now()->diffInMinutes(\Illuminate\Support\Carbon::parse($status['time'])) >= 2)
                    · The scheduler does not run. Start it, or run php artisan agents:android
                @endif
            </dd>
        @endif
    </dl>
    @foreach ($problems as $problem)
        <p class="text-danger-600 dark:text-danger-400">{{ $problem }}</p>
    @endforeach
    @if ($key)
        <p class="text-gray-500 dark:text-gray-400">Back up {{ $builder->keyPath() }} and signing.json next to it. Phones only install updates that are signed with this key: without it every phone has to remove the app and be connected again.</p>
    @endif
</div>
