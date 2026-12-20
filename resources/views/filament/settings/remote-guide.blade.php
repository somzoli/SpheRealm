{{-- Which port belongs to which setting, and how to look it up. --}}
@php
    $steps = [
        [
            'title' => '1. Gateway: "Listens on" and "Port"',
            'text' => "The gateway opens this port itself, so any free one will do. The usual one is 8090. The web server has to forward to the same port: compare it with the proxy_pass line.",
            'commands' => [
                'Is the gateway running, and on which port?' => 'sudo ss -ltnp | grep node',
                "Is port $gateway taken by something else?" => "sudo ss -ltnp | grep ':$gateway '",
                'Which port does nginx forward to?' => 'sudo grep -rn -A2 remote-gateway /etc/nginx/',
            ],
        ],
        [
            'title' => '2. guacd: "guacd address" and "guacd port"',
            'text' => 'guacd listens on 4822 unless it was changed. With the docker-compose.yml of the panel the address is 127.0.0.1. In the PORTS column of Docker the number before the arrow is the one needed here.',
            'commands' => [
                'guacd in Docker' => 'docker ps --filter ancestor=guacamole/guacd:1.6.0',
                'guacd installed as a package' => 'sudo ss -ltnp | grep guacd',
            ],
        ],
        [
            'title' => '3. "Address for browsers"',
            'text' => 'Leave it empty when the web server forwards /remote-gateway. The answer to this command shows whether it does: 426 is right, 502 means the gateway is not running, 404 means the forwarding is missing.',
            'commands' => [
                'Run on any computer' => "curl -i --http1.1 $url",
            ],
        ],
        [
            'title' => '4. Ports of the computers',
            'text' => 'These are not set here but at each computer (Device Management, Devices, Edit, Port). Empty means the usual port: 22 for Linux (SSH), 3389 for Windows (RDP), 5900 for MacOs (VNC).',
            'commands' => [
                'Linux: port of SSH' => 'sudo ss -ltnp | grep sshd',
                'Windows, in PowerShell: port of Remote Desktop' => "Get-ItemPropertyValue 'HKLM:\\System\\CurrentControlSet\\Control\\Terminal Server\\WinStations\\RDP-Tcp' PortNumber",
                'MacOs: is Screen Sharing on?' => 'sudo lsof -nP -iTCP:5900 -sTCP:LISTEN',
                'On the server of the panel: does the computer answer?' => 'nc -zv COMPUTER 3389',
            ],
        ],
    ];
@endphp

<div class="space-y-6 text-sm text-gray-600 dark:text-gray-300">
    <div>
        <p>A connection goes through these ports. Run the commands on the server of the panel, unless they say otherwise.</p>
        <ol class="mt-3 space-y-1 rounded-lg bg-gray-50 p-3 dark:bg-white/5">
            <li>Browser → web server: <strong>443</strong> (HTTPS)</li>
            <li>Web server → gateway: <strong>{{ $gateway }}</strong></li>
            <li>Gateway → guacd: <strong>{{ $guacd }}</strong></li>
            <li>guacd → computer: <strong>22</strong>, <strong>3389</strong> or <strong>5900</strong></li>
            <li>Computer with an agent → web server: <strong>443</strong>, so none of the last ones has to be open</li>
        </ol>
        <p class="mt-3">Only 443 has to be open to the browsers. Keep the gateway and guacd closed in the firewall: guacd has no login of its own.</p>
    </div>

    @foreach ($steps as $step)
        <section>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $step['title'] }}</h3>
            <p class="mt-1">{{ $step['text'] }}</p>
            <dl class="mt-3 space-y-3">
                @foreach ($step['commands'] as $label => $command)
                    <div>
                        <dt class="font-medium text-gray-950 dark:text-white">{{ $label }}</dt>
                        <dd><code class="mt-1 block overflow-x-auto whitespace-pre rounded-lg bg-gray-100 p-2 font-mono text-xs text-gray-950 select-all dark:bg-white/10 dark:text-white">{{ $command }}</code></dd>
                    </div>
                @endforeach
            </dl>
        </section>
    @endforeach

    <p>Afterwards press "Check": it tries the gateway, guacd and the address for browsers with the values of the form.</p>
</div>
