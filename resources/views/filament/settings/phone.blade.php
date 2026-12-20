<div class="flex flex-col items-center gap-4 text-center text-sm">
    <img src="{{ $qr }}" alt="QR code that connects a phone" class="w-64 rounded-lg bg-white p-2">
    <p>Scan it with the camera of the phone. The page it opens installs the app and connects it.</p>
    <p class="break-all text-gray-500 dark:text-gray-400">{{ $url }}</p>
    @unless ($stored)
        <p class="text-danger-600 dark:text-danger-400">The app is not stored on this server yet, so it has to be installed in another way. See Android in README.md.</p>
    @endunless
    <p class="text-gray-500 dark:text-gray-400">It is only shown now. It adds devices to the panel, so treat it like a password.</p>
</div>
