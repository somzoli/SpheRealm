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

    // Address the gateway listens on, and where it finds guacd.
    'gateway_host' => env('REMOTE_GATEWAY_HOST', '127.0.0.1'),
    'gateway_port' => env('REMOTE_GATEWAY_PORT', 8090),
    'guacd_host' => env('GUACD_HOST', '127.0.0.1'),
    'guacd_port' => env('GUACD_PORT', 4822),

    // Address guacd uses to reach the gateway, for computers with an agent. An IP address is also
    // the one the tunnels listen on; with a name (host.docker.internal) they listen on 127.0.0.1.
    'tunnel_host' => env('REMOTE_TUNNEL_HOST', '127.0.0.1'),

    // Seconds to wait for a computer before the login is asked for.
    'connect_timeout' => 3,
];
