<dl class="divide-y divide-gray-200 text-sm dark:divide-white/10">
    @foreach ($attributes as $name => $values)
        <div class="grid grid-cols-3 gap-4 py-2">
            <dt class="break-words font-medium text-gray-500 dark:text-gray-400">{{ $name }}</dt>
            <dd class="col-span-2 break-words text-gray-950 dark:text-white">
                @foreach ($values as $value)
                    <div>{{ $value }}</div>
                @endforeach
            </dd>
        </div>
    @endforeach
</dl>
