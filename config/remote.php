<?php

return [
    // Shared secret of the panel and the gateway process: 64 hex characters (openssl rand -hex 32).
    'key' => env('REMOTE_GATEWAY_KEY'),

    // Address browsers use to reach the gateway. Empty: /remote-gateway on the host of the panel.
    'url' => env('REMOTE_GATEWAY_URL'),

    // Windows hosts use self-signed RDP certificates unless the domain issues them.
    'rdp_ignore_certificate' => env('REMOTE_RDP_IGNORE_CERT', true),

    // Keyboard layout of RDP sessions, e.g. en-us-qwerty or hu-hu-qwertz.
    'rdp_keyboard' => env('REMOTE_RDP_KEYBOARD', 'en-us-qwerty'),

    'connect_timeout' => 3,
];
