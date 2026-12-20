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
        #viewport { position: relative; flex-shrink: 0; overflow: hidden; }
        #displays { display: flex; gap: 4px; }
        #displays [aria-pressed="true"] { background: #0f766e; border-color: #14b8a6; }
        #picker { position: absolute; inset: 0; z-index: 5; cursor: crosshair; touch-action: none; user-select: none; }
        #picker p { position: absolute; top: 16px; left: 50%; transform: translateX(-50%); margin: 0; padding: 8px 16px; border-radius: 8px; background: rgb(17 24 39 / .9); pointer-events: none; }
        #picker-box { position: absolute; box-sizing: border-box; border: 2px solid #14b8a6; background: rgb(20 184 166 / .2); pointer-events: none; }
        #message { position: absolute; inset: 0; z-index: 10; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 16px; padding: 16px; text-align: center; background: rgb(0 0 0 / .8); }
        #message p { margin: 0; font-size: 16px; }
    </style>
    @vite('resources/js/console.js')
</head>
<body>
    <div id="console" data-url="{{ $url }}" data-query="{{ $query }}" data-protocol="{{ $protocol }}" data-client="{{ $client }}">
        <header>
            <a href="{{ $back }}">Computers</a>
            <strong>{{ $name }}</strong>
            <span id="status" role="status">Connecting ({{ strtoupper($protocol) }})</span>
            {{-- A Mac sends all of its displays as one picture. The other protocols have a single display. --}}
            <div id="displays" role="group" aria-label="Displays" @if ($protocol !== 'vnc') hidden @endif>
                <button type="button" data-display="0" aria-pressed="true">All displays</button>
                <button type="button" data-display="1" aria-pressed="false" title="The left or the top one">Display 1</button>
                <button type="button" data-display="2" aria-pressed="false" title="The right or the bottom one">Display 2</button>
                <button type="button" id="adjust-display" title="Draw around the display if it was not found correctly" hidden>Adjust</button>
            </div>
            @if ($protocol === 'rdp')
                <button type="button" id="ctrl-alt-del">Ctrl+Alt+Del</button>
            @else
                <button type="button" id="ctrl-alt-del" hidden>Ctrl+Alt+Del</button>
            @endif
            <button type="button" id="fullscreen">Full screen</button>
        </header>
        <main id="screen">
            <div id="picker" hidden>
                <p></p>
                <div id="picker-box" hidden></div>
            </div>
            <div id="message" role="alert" hidden>
                <p></p>
                <a href="{{ $back }}">Back to computers</a>
            </div>
        </main>
    </div>
</body>
</html>
