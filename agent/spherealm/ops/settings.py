"""The most used settings of the operating system.

Each one is (key, group, label, type, read, write, extra). A setting that cannot be read on this
computer is left out, so the panel only shows what works here.
"""
import os
import re

from ..paths import LINUX, MACOS, WINDOWS
from ..shell import OpError, powershell, run, succeeds

NAME = re.compile(r'[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?')
MINUTES = [[0, 'Never']] + [[minutes, f'{minutes} minutes'] for minutes in (5, 10, 15, 30, 60, 120, 180)]


def _computer_name(value: str) -> str:
    if not NAME.fullmatch(str(value)) or (WINDOWS and len(value) > 15):
        raise OpError('Use letters, digits and hyphens, at most %d characters.' % (15 if WINDOWS else 63))
    return value


def _choice(value, options: list):
    """Only what was offered is accepted."""
    for option in options:
        if str(option[0]) == str(value):
            return option[0]
    raise OpError('This value cannot be chosen.')


def _zones() -> list:
    """Time zones of a Unix system."""
    found = set()
    for table in ('zone1970.tab', 'zone.tab'):
        try:
            with open(f'/usr/share/zoneinfo/{table}', encoding='utf-8') as file:
                found |= {line.split('\t')[2].strip() for line in file if not line.startswith('#') and line.count('\t') >= 2}
        except OSError:
            pass
    return [[zone, zone] for zone in sorted(found | {'UTC'})]


def _zone() -> str:
    target = os.path.realpath('/etc/localtime')
    return target.split('zoneinfo/')[-1] if 'zoneinfo/' in target else 'UTC'


# --------------------------------------------------------------------------- Linux

def _ssh_unit() -> str:
    units = run('systemctl', 'list-unit-files', '--no-legend', '--no-pager', 'ssh.service', 'sshd.service', check=False)
    return 'ssh.service' if 'ssh.service' in units.split() else 'sshd.service'


def _linux() -> list:
    def show(tool: str, field: str) -> str:
        return run(tool, 'show', '-p', field, '--value').strip()

    def ssh() -> bool:
        unit = _ssh_unit()
        if not succeeds('systemctl', 'cat', unit):
            raise OpError('not installed')
        return succeeds('systemctl', 'is-active', unit)

    def unattended() -> bool:
        if not os.path.exists('/usr/bin/unattended-upgrade'):
            raise OpError('not installed')
        return '"1"' in ''.join(re.findall(r'^APT::Periodic::Unattended-Upgrade .*$', run('apt-config', 'dump'), re.M))

    def set_unattended(value: bool) -> None:
        with open('/etc/apt/apt.conf.d/20auto-upgrades', 'w', encoding='ascii') as file:
            file.write('APT::Periodic::Update-Package-Lists "1";\nAPT::Periodic::Unattended-Upgrade "%d";\n' % value)

    def unit_toggle(unit: str) -> tuple:
        def read() -> bool:
            if not succeeds('systemctl', 'cat', unit):
                raise OpError('not installed')
            return succeeds('systemctl', 'is-enabled', unit)
        return read, lambda value: run('systemctl', 'enable' if value else 'disable', '--now', unit)

    def locales() -> list:
        return [[name, name] for name in run('localectl', 'list-locales').split()]

    def ufw() -> bool:
        return 'Status: active' in run('ufw', 'status')

    return [
        ('hostname', 'General', 'Computer name', 'text', lambda: run('hostnamectl', 'hostname', check=False).strip() or os.uname().nodename,
         lambda value: run('hostnamectl', 'set-hostname', _computer_name(value)), {}),
        ('locale', 'General', 'Language of the system', 'select',
         lambda: re.search(r'LANG=(\S+)', run('localectl', 'status')).group(1),
         lambda value: run('localectl', 'set-locale', f'LANG={_choice(value, locales())}'), {'options': locales}),
        ('target', 'General', 'Start with', 'select', lambda: run('systemctl', 'get-default').strip(),
         lambda value: run('systemctl', 'set-default', _choice(value, TARGETS)), {'options': lambda: TARGETS}),
        ('timezone', 'Date and time', 'Time zone', 'select', _zone,
         lambda value: run('timedatectl', 'set-timezone', _choice(value, _zones())), {'options': _zones}),
        ('ntp', 'Date and time', 'Set the time automatically', 'toggle', lambda: show('timedatectl', 'NTP') == 'yes',
         lambda value: run('timedatectl', 'set-ntp', 'true' if value else 'false'), {}),
        ('ssh', 'Remote access', 'SSH server', 'toggle', ssh,
         lambda value: run('systemctl', 'enable' if value else 'disable', '--now', _ssh_unit()), {}),
        ('ufw', 'Security', 'Firewall (ufw)', 'toggle', ufw, lambda value: run('ufw', '--force', 'enable' if value else 'disable'), {}),
        ('firewalld', 'Security', 'Firewall (firewalld)', 'toggle', *unit_toggle('firewalld.service'), {}),
        ('updates', 'Updates', 'Install security updates automatically', 'toggle', unattended, set_unattended, {}),
        ('dnf', 'Updates', 'Install updates automatically (dnf)', 'toggle', *unit_toggle('dnf-automatic-install.timer'), {}),
    ]


TARGETS = [['graphical.target', 'Graphical desktop'], ['multi-user.target', 'Text console']]


# ----------------------------------------------------------------------------- Mac

def _mac() -> list:
    firewall = '/usr/libexec/ApplicationFirewall/socketfilterfw'
    updates = '/Library/Preferences/com.apple.SoftwareUpdate'

    def daemon(label: str, plist: str) -> tuple:
        def write(value: bool) -> None:
            run('launchctl', 'enable' if value else 'disable', f'system/{label}')
            loaded = succeeds('launchctl', 'print', f'system/{label}')
            if value and not loaded:
                run('launchctl', 'bootstrap', 'system', f'/System/Library/LaunchDaemons/{plist}')
            elif loaded and not value:
                run('launchctl', 'bootout', f'system/{label}')
        return (lambda: succeeds('launchctl', 'print', f'system/{label}')), write

    def name(value: str) -> None:
        _computer_name(value)
        for field in ('ComputerName', 'HostName', 'LocalHostName'):
            run('scutil', '--set', field, value)

    def sleep(field: str) -> tuple:
        return (lambda: int(re.search(rf'^\s*{field}\s+(\d+)', run('pmset', '-g'), re.M).group(1)),
                lambda value: run('pmset', '-a', field, str(_choice(value, MINUTES))))

    def preference(field: str) -> tuple:
        return (lambda: run('defaults', 'read', updates, field, check=False).strip() != '0',
                lambda value: run('defaults', 'write', updates, field, '-bool', 'true' if value else 'false'))

    return [
        ('hostname', 'General', 'Computer name', 'text', lambda: run('scutil', '--get', 'ComputerName').strip(), name, {}),
        ('timezone', 'Date and time', 'Time zone', 'select', _zone,
         lambda value: run('systemsetup', '-settimezone', _choice(value, _zones())), {'options': _zones}),
        ('ntp', 'Date and time', 'Set the time automatically', 'toggle',
         lambda: re.search(r': (On|Off)', run('systemsetup', '-getusingnetworktime')).group(1) == 'On',
         lambda value: run('systemsetup', '-setusingnetworktime', 'on' if value else 'off'), {}),
        ('ssh', 'Remote access', 'Remote Login (SSH)', 'toggle', *daemon('com.openssh.sshd', 'ssh.plist'), {}),
        ('vnc', 'Remote access', 'Screen Sharing', 'toggle', *daemon('com.apple.screensharing', 'com.apple.screensharing.plist'), {}),
        ('firewall', 'Security', 'Firewall', 'toggle', lambda: 'disabled' not in run(firewall, '--getglobalstate').lower(),
         lambda value: run(firewall, '--setglobalstate', 'on' if value else 'off'), {}),
        ('updates', 'Updates', 'Look for updates automatically', 'toggle', *preference('AutomaticCheckEnabled'), {}),
        ('updates_install', 'Updates', 'Install system updates automatically', 'toggle', *preference('AutomaticallyInstallMacOSUpdates'), {}),
        ('sleep', 'Power', 'Sleep after', 'select', *sleep('sleep'), {'options': lambda: MINUTES}),
        ('displaysleep', 'Power', 'Turn the display off after', 'select', *sleep('displaysleep'), {'options': lambda: MINUTES}),
    ]


# ------------------------------------------------------------------------- Windows

def _windows() -> list:
    def toggle(key: str, group: str, label: str, read: str, write: str, **extra) -> tuple:
        return key, group, label, 'toggle', lambda: powershell(f'ConvertTo-Json ([bool]({read}))'), lambda value: powershell(write, value=bool(value)), extra

    def zones() -> list:
        return powershell('ConvertTo-Json -Compress @([TimeZoneInfo]::GetSystemTimeZones() | ForEach-Object { ,@($_.Id, $_.DisplayName) })')

    def plans() -> list:
        return powershell(r'ConvertTo-Json -Compress @(Get-CimInstance -Namespace root\cimv2\power Win32_PowerPlan | ForEach-Object { ,@(($_.InstanceID -replace ".*\{|\}.*", ""), $_.ElementName) })')

    def idle(group: str, setting: str) -> int:
        # The text of powercfg is translated, its last two numbers are always the ones on mains and on battery.
        return int(re.findall(r'0x([0-9a-fA-F]{8})', run('powercfg.exe', '/query', 'SCHEME_CURRENT', group, setting))[-2], 16) // 60

    firewall = [toggle(
        f'firewall_{profile.lower()}', 'Security', f'Firewall: {label}', f"(Get-NetFirewallProfile -Name {profile}).Enabled -eq 'True'",
        f"Set-NetFirewallProfile -Name {profile} -Enabled $(if ($in.value) {{ 'True' }} else {{ 'False' }})",
    ) for profile, label in (('Domain', 'domain networks'), ('Private', 'private networks'), ('Public', 'public networks'))]
    policy = r'HKLM:\SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate\AU'

    return [
        ('hostname', 'General', 'Computer name', 'text',
         lambda: powershell(r"ConvertTo-Json (Get-ItemPropertyValue 'HKLM:\SYSTEM\CurrentControlSet\Control\ComputerName\ComputerName' ComputerName)"),
         lambda value: powershell('Rename-Computer -NewName $in.value -Force -WarningAction SilentlyContinue', value=_computer_name(value)),
         {'help': 'Used after a restart. A computer of a domain has to be renamed with a domain account.'}),
        ('timezone', 'Date and time', 'Time zone', 'select', lambda: powershell('ConvertTo-Json ([TimeZoneInfo]::Local.Id)'),
         lambda value: powershell('Set-TimeZone -Id $in.value', value=_choice(value, zones())), {'options': zones}),
        toggle('ntp', 'Date and time', 'Set the time automatically', "(Get-Service W32Time).StartType -ne 'Disabled'",
               "if ($in.value) { Set-Service W32Time -StartupType Automatic; Start-Service W32Time } else { Stop-Service W32Time -Force; Set-Service W32Time -StartupType Disabled }"),
        toggle('rdp', 'Remote access', 'Remote Desktop', r"(Get-ItemPropertyValue 'HKLM:\System\CurrentControlSet\Control\Terminal Server' fDenyTSConnections) -eq 0",
               r"""Set-ItemProperty 'HKLM:\System\CurrentControlSet\Control\Terminal Server' fDenyTSConnections $(if ($in.value) { 0 } else { 1 })
# The group by its number: its name is translated.
Set-NetFirewallRule -Group '@FirewallAPI.dll,-28752' -Enabled $(if ($in.value) { 'True' } else { 'False' })"""),
        *firewall,
        toggle('updates', 'Updates', 'Install updates automatically', f"(Get-ItemProperty '{policy}' -ErrorAction SilentlyContinue).NoAutoUpdate -ne 1",
               f"if (-not (Test-Path '{policy}')) {{ New-Item '{policy}' -Force | Out-Null }}; Set-ItemProperty '{policy}' NoAutoUpdate $(if ($in.value) {{ 0 }} else {{ 1 }}) -Type DWord",
               help='A group policy of the domain wins over this.'),
        ('plan', 'Power', 'Power plan', 'select',
         lambda: re.search(r'[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}', run('powercfg.exe', '/getactivescheme')).group(0),
         lambda value: run('powercfg.exe', '/setactive', _choice(value, plans())), {'options': plans}),
        ('sleep', 'Power', 'Sleep after (on mains)', 'select', lambda: idle('SUB_SLEEP', 'STANDBYIDLE'),
         lambda value: run('powercfg.exe', '/change', 'standby-timeout-ac', str(_choice(value, MINUTES))), {'options': lambda: MINUTES}),
        ('displaysleep', 'Power', 'Turn the display off after (on mains)', 'select', lambda: idle('SUB_VIDEO', 'VIDEOIDLE'),
         lambda value: run('powercfg.exe', '/change', 'monitor-timeout-ac', str(_choice(value, MINUTES))), {'options': lambda: MINUTES}),
    ]


def _all() -> list:
    return _windows() if WINDOWS else _mac() if MACOS else _linux() if LINUX else []


def listing() -> list:
    result = []
    for key, group, label, kind, read, _, extra in _all():
        try:
            item = {'key': key, 'group': group, 'label': label, 'type': kind, 'value': read(), 'help': extra.get('help')}
            if kind == 'select':
                options = [list(option) for option in extra['options']()]
                if item['value'] not in [option[0] for option in options]:
                    options.insert(0, [item['value'], str(item['value'])])
                item['options'] = options
        except (OpError, OSError, AttributeError, ValueError, IndexError):
            continue
        result.append(item)
    return result


def change(key: str, value) -> None:
    for name, _, _, kind, _, write, _ in _all():
        if name == key:
            write(bool(value) if kind == 'toggle' else value)
            return
    raise OpError('Unknown setting.')


OPS = {'setting.list': listing, 'setting.set': change}
