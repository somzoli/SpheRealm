"""Services (systemd units, Windows services, launchd daemons)."""
from ..paths import LINUX, WINDOWS
from ..shell import OpError, as_list, powershell, run

OWN = ('spherealm-agent.service', 'SpheRealm Agent', 'hu.spherealm.agent')


def listing() -> list:
    if WINDOWS:
        return as_list(powershell('''ConvertTo-Json -Compress @(Get-Service | ForEach-Object {
    @{ name = $_.Name; description = $_.DisplayName; running = ($_.Status -eq 'Running'); state = "$($_.Status)"; start = "$($_.StartType)" } })'''))
    if LINUX:
        start = {}
        for line in run('systemctl', 'list-unit-files', '--type=service', '--no-legend', '--no-pager', '--plain').splitlines():
            fields = line.split()
            if len(fields) >= 2:
                start[fields[0]] = fields[1]
        result = []
        for line in run('systemctl', 'list-units', '--type=service', '--all', '--no-legend', '--no-pager', '--plain').splitlines():
            fields = line.split(None, 4)
            if len(fields) >= 4 and fields[1] != 'not-found':
                result.append({'name': fields[0], 'description': fields[4] if len(fields) > 4 else '', 'running': fields[2] == 'active',
                               'state': f'{fields[2]} ({fields[3]})', 'start': start.get(fields[0], '')})
        return result
    result = []
    for line in run('launchctl', 'list').splitlines()[1:]:
        pid, status, name = line.split('\t')
        result.append({'name': name, 'description': '', 'running': pid != '-', 'start': '',
                       'state': f'Running ({pid})' if pid != '-' else 'Stopped' + ('' if status == '0' else f' (code {status})')})
    return result


def control(name: str, action: str) -> None:
    if action not in ('start', 'stop', 'restart', 'enable', 'disable'):
        raise OpError('Unknown action.')
    if name in OWN and action in ('stop', 'disable'):
        raise OpError('This is the agent itself.')
    if name.startswith('-'):
        raise OpError('Wrong name.')
    if WINDOWS:
        powershell({
            'start': 'Start-Service -Name $in.name', 'stop': 'Stop-Service -Name $in.name -Force',
            'restart': 'Restart-Service -Name $in.name -Force', 'enable': 'Set-Service -Name $in.name -StartupType Automatic',
            'disable': 'Set-Service -Name $in.name -StartupType Disabled',
        }[action], name=name)
    elif LINUX:
        run('systemctl', action, '--', name, timeout=90)
    else:
        target = f'system/{name}'
        run('launchctl', *{
            'start': ('kickstart', target), 'stop': ('kill', 'SIGTERM', target), 'restart': ('kickstart', '-k', target),
            'enable': ('enable', target), 'disable': ('disable', target),
        }[action])


OPS = {'service.list': listing, 'service.control': control}
