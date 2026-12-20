<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Connect this phone - SpheRealm</title>
    <style>
        :root { color-scheme: light dark; }
        body { margin: 0 auto; max-width: 480px; padding: 24px; font: 16px/1.5 system-ui, sans-serif; }
        h1 { font-size: 24px; }
        a.button { display: block; padding: 14px; border-radius: 8px; background: #0f766e; color: #fff; text-align: center; text-decoration: none; font-weight: 600; }
        .note { opacity: .75; font-size: 14px; }
        [hidden] { display: none !important; }
    </style>
</head>
<body>
    <h1>Connect this phone</h1>
    <p id="problem" role="alert">This page needs JavaScript.</p>
    <div id="steps" hidden>
        <h2>1. Install the app</h2>
        @if ($app['file'])
            <p><a class="button" href="{{ route('agent-app.download', absolute: false) }}">Download SpheRealm Agent {{ $app['version'] }}</a></p>
            <p class="note">Open the downloaded file. Android asks whether this browser may install apps.</p>
        @else
            <p>The app is not stored on this server yet. Ask your administrator for it.</p>
        @endif
        <h2>2. Connect it</h2>
        <p>Come back to this page after the installation.</p>
        <p><a class="button" id="connect">Open the app</a></p>
        <p class="note">The app shows the address of the panel and asks before it connects.</p>
    </div>
    <script>
        const token = location.hash.slice(1);
        const problem = document.getElementById('problem');
        if (!/Android/i.test(navigator.userAgent)) problem.textContent = 'Open this page on an Android phone or tablet.';
        else if (!/^[A-Za-z0-9]{20,}$/.test(token)) problem.textContent = 'The link is not complete. Scan the QR code of the panel again.';
        else {
            const query = new URLSearchParams({ server: @js($server), token });
            // With the name of the package no other app can take the link.
            document.getElementById('connect').href = `intent://enroll?${query}#Intent;scheme=spherealm;package=app.spherealm.agent;end`;
            problem.hidden = true;
            document.getElementById('steps').hidden = false;
        }
    </script>
</body>
</html>
