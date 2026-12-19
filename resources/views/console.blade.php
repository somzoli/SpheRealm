<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $name }} - {{ config('app.name') }}</title>
    <style>
        [hidden] { display: none !important; }
        html, body { margin: 0; height: 100%; }
        #console { display: flex; flex-direction: column; height: 100%; background: #000; color: #e5e7eb; font: 14px system-ui, sans-serif; }
        header { display: flex; align-items: center; gap: 12px; padding: 8px 16px; background: #111827; }
        header strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        #status { flex: 1; color: #9ca3af; white-space: nowrap; }
        a, button { color: #e5e7eb; background: #1f2937; border: 1px solid #374151; border-radius: 8px; padding: 6px 12px; font: inherit; text-decoration: none; cursor: pointer; white-space: nowrap; }
        a:hover, button:hover { background: #374151; }
        a:focus-visible, button:focus-visible { outline: 2px solid #14b8a6; outline-offset: 2px; }
        #screen { position: relative; flex: 1; min-height: 0; overflow: hidden; display: flex; align-items: center; justify-content: center; }
        #screen > div { flex-shrink: 0; }
        #message { position: absolute; inset: 0; z-index: 10; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 16px; padding: 16px; text-align: center; background: rgb(0 0 0 / .8); }
        #message p { margin: 0; font-size: 16px; }
    </style>
    @vite('resources/js/console.js')
</head>
<body>
    <div id="console" data-url="{{ $url }}" data-query="{{ $query }}" data-protocol="{{ $protocol }}">
        <header>
            <a href="{{ $back }}">Computers</a>
            <strong>{{ $name }}</strong>
            <span id="status" role="status">Connecting ({{ strtoupper($protocol) }})</span>
            @if ($protocol === 'rdp')
                <button type="button" id="ctrl-alt-del">Ctrl+Alt+Del</button>
            @else
                <button type="button" id="ctrl-alt-del" hidden>Ctrl+Alt+Del</button>
            @endif
            <button type="button" id="fullscreen">Full screen</button>
        </header>
        <main id="screen">
            <div id="message" role="alert" hidden>
                <p></p>
                <a href="{{ $back }}">Back to computers</a>
            </div>
        </main>
    </div>
</body>
</html>
