"""More about the computer for the overview: hardware, system, security, network, battery and displays.

Computers differ, so nothing here is certain to be there: what cannot be read is None or left out,
and a part that fails does not take the others with it. The panel hides what is missing.
"""
import json
import logging
import os
import re
import shlex
from pathlib import Path

from ..paths import LINUX, MACOS, WINDOWS, read_versions
from ..shell import OpError, powershell, run
from .settings import _zone

log = logging.getLogger('spherealm')
WAIT = 10  # seconds for one tool


def _read(path) -> str:
    try:
        return Path(path).read_text(encoding='utf-8', errors='replace').strip('\0 \n')
    except OSError:
        return ''


def _out(*command: str) -> str:
    try:
        return run(*command, timeout=WAIT, check=False).strip()
    except (OpError, OSError):
        return ''


def _find(pattern: str, text: str):
    found = re.search(pattern, text, re.M)
    return found.group(1).strip() if found else None


def _number(value):
    try:
        return int(value)
    except (TypeError, ValueError):
        return None


def _real(value):
    """Makers leave placeholders where nobody filled in the name or the serial number."""
    text = str(value or '').strip()
    return None if re.fullmatch(r'(?i)|to be filled.*|default string|system (manufacturer|product name|serial number|version)|not (specified|applicable)|none|unknown|o\.e\.m\.?|0+', text) else text


def _load():
    return round(os.getloadavg()[0], 2)


# --------------------------------------------------------------------------- Linux

def _linux_hardware() -> dict:
    dmi = Path('/sys/class/dmi/id')
    processors = _read('/proc/cpuinfo')
    cores = {(_find(r'^physical id\s*:\s*(\d+)', block), _find(r'^core id\s*:\s*(\d+)', block)) for block in processors.split('\n\n')} - {(None, None)}
    virtual = _out('systemd-detect-virt')
    graphics = []
    for line in _out('lspci', '-mm').splitlines():
        fields = shlex.split(line)
        if len(fields) > 3 and re.match(r'VGA|3D|Display', fields[1]):
            graphics.append(f'{fields[2]} {fields[3]}')
    return {
        'manufacturer': _real(_read(dmi / 'sys_vendor')), 'model': _real(_read(dmi / 'product_name')) or _read('/proc/device-tree/model') or None,
        'serial': _real(_read(dmi / 'product_serial')), 'chip': _find(r'^model name\s*:\s*(.+)', processors), 'cores': len(cores) or None,
        'graphics': graphics, 'firmware': ' '.join(filter(None, (_real(_read(dmi / 'bios_version')), _read(dmi / 'bios_date')))) or None,
        'virtual': virtual if virtual and virtual != 'none' else None,
    }


def _linux_software() -> dict:
    language = _find(r'^LANG="?([^"\n]+)', _read('/etc/locale.conf') or _read('/etc/default/locale'))
    # Only Debian and its relatives leave this file, elsewhere it is not known.
    restart = os.path.exists('/run/reboot-required') if os.path.exists('/etc/debian_version') else None
    return {'language': language, 'timezone': _zone(), 'restart': restart}


def _linux_security() -> dict:
    source = _out('findmnt', '-nvo', 'SOURCE', '/')
    below = _out('lsblk', '-snro', 'TYPE', source).split() if source.startswith('/dev/') else []
    ufw = _read('/etc/ufw/ufw.conf')
    active = _out('systemctl', 'is-active', 'firewalld.service', 'nftables.service').split()
    try:
        secure_boot = Path('/sys/firmware/efi/efivars/SecureBoot-8be4df61-93ca-11d2-aa0d-00e098032b8c').read_bytes()[-1] == 1
    except (OSError, IndexError):
        secure_boot = None
    enforce = _read('/sys/fs/selinux/enforce')
    return {
        'encrypted': 'crypt' in below if below else None,
        # Rules can also be loaded by hand, so "off" is only said about a firewall that is installed.
        'firewall': True if 'active' in active or re.search(r'^ENABLED=yes', ufw, re.M) else False if ufw else None,
        'secure_boot': secure_boot,
        'protection': f'SELinux ({"enforcing" if enforce == "1" else "permissive"})' if enforce else 'AppArmor' if _read('/sys/module/apparmor/parameters/enabled') == 'Y' else None,
    }


def _linux_connection():
    route = _out('ip', 'route', 'show', 'default').split('\n')[0]
    name = _find(r'\bdev (\S+)', route)
    if not name:
        return None
    card = Path('/sys/class/net') / name
    servers = re.findall(r'^nameserver\s+(\S+)', _read('/etc/resolv.conf'), re.M)
    if servers == ['127.0.0.53']:  # systemd-resolved: the real ones are here
        servers = re.findall(r'^nameserver\s+(\S+)', _read('/run/systemd/resolve/resolv.conf'), re.M) or servers
    speed = _number(_read(card / 'speed'))
    return {
        'interface': name, 'kind': 'Wi-Fi' if (card / 'wireless').exists() else 'Ethernet' if (card / 'device').exists() else 'Virtual',
        'gateway': _find(r'\bvia (\S+)', route), 'dns': servers, 'mac': _read(card / 'address') or None, 'speed': speed if speed and speed > 0 else None,
    }


def _linux_battery():
    for supply in sorted(Path('/sys/class/power_supply').glob('*')):
        # A mouse or a headset has scope Device.
        if _read(supply / 'type') != 'Battery' or _read(supply / 'scope') == 'Device':
            continue
        level = _number(_read(supply / 'capacity'))
        if level is None:
            continue
        full, design = next(((_number(_read(supply / f'{unit}_full')), _number(_read(supply / f'{unit}_full_design'))) for unit in ('energy', 'charge')
                             if (supply / f'{unit}_full').exists()), (None, None))
        return {
            'level': level, 'charging': _read(supply / 'status') != 'Discharging', 'capacity': min(100, round(full * 100 / design)) if full and design else None,
            'cycles': _number(_read(supply / 'cycle_count')) or None, 'technology': _real(_read(supply / 'technology')),
        }
    return None


def _linux_displays() -> list:
    found = []
    for output in sorted(Path('/sys/class/drm').glob('card*-*')):
        if _read(output / 'status') == 'connected':
            found.append({'name': output.name.split('-', 1)[1], 'mode': (_read(output / 'modes').splitlines() or [None])[0]})
    return found


# --------------------------------------------------------------------------- macOS

def _profile(kind: str) -> list:
    return json.loads(_out('system_profiler', kind, '-json') or '{}').get(kind, [])


def _mac_hardware() -> dict:
    about = (_profile('SPHardwareDataType') or [{}])[0]
    return {
        'manufacturer': 'Apple', 'model': ' '.join(filter(None, (about.get('machine_name'), f"({about['machine_model']})" if about.get('machine_model') else ''))) or None,
        'serial': about.get('serial_number'), 'chip': _out('sysctl', '-n', 'machdep.cpu.brand_string') or None,
        'cores': _number(_out('sysctl', '-n', 'hw.physicalcpu')), 'firmware': about.get('boot_rom_version'),
        'virtual': 'Yes' if _out('sysctl', '-n', 'kern.hv_vmm_present') == '1' else None,
    }


def _mac_software() -> dict:
    return {
        'build': _out('sw_vers', '-buildVersion') or None, 'timezone': _zone(),
        'language': _out('defaults', 'read', '/Library/Preferences/.GlobalPreferences', 'AppleLocale') or None,
    }


def _mac_security() -> dict:
    def state(text: str, on: str, off: str):
        return True if re.search(on, text) else False if re.search(off, text) else None

    return {
        'encrypted': state(_out('fdesetup', 'status'), r'FileVault is On', r'FileVault is Off'),
        'firewall': state(_out('/usr/libexec/ApplicationFirewall/socketfilterfw', '--getglobalstate'), r'State = [12]', r'State = 0'),
        'integrity': state(_out('csrutil', 'status'), r'status: enabled', r'status: disabled'),
        'gatekeeper': state(_out('spctl', '--status'), r'assessments enabled', r'assessments disabled'),
    }


def _mac_connection():
    route = _out('route', '-n', 'get', 'default')
    name = _find(r'interface: (\S+)', route)
    if not name:
        return None
    card = _out('ifconfig', name)
    kind = _find(rf'^Hardware Port: (.+)\nDevice: {re.escape(name)}$', _out('networksetup', '-listallhardwareports'))
    # The first resolver is the one for everything, the others are for single domains.
    first = _out('scutil', '--dns').split('resolver #2')[0]
    speed = _find(r'media:.*?\((\d+G?)base', card)
    return {
        'interface': name, 'kind': kind, 'gateway': _find(r'gateway: (\S+)', route), 'dns': re.findall(r'nameserver\[\d+\] : (\S+)', first),
        'mac': _find(r'^\s*ether (\S+)', card), 'speed': int(speed[:-1]) * 1000 if speed and speed.endswith('G') else _number(speed),
    }


def _mac_battery():
    state = _out('pmset', '-g', 'batt')
    level = _find(r'InternalBattery.*?(\d+)%', state)
    if level is None:
        return None
    health = {}
    for part in _profile('SPPowerDataType'):
        health.update(part.get('sppower_battery_health_info') or {})
    return {
        'level': int(level), 'charging': "'AC Power'" in state, 'health': health.get('sppower_battery_health'),
        'cycles': _number(health.get('sppower_battery_cycle_count')),
        'capacity': _number(str(health.get('sppower_battery_health_maximum_capacity', '')).rstrip('%')),
    }


def _mac_displays() -> dict:
    cards = _profile('SPDisplaysDataType')
    return {
        'graphics': [card['sppci_model'] for card in cards if card.get('sppci_model')],
        'displays': [{'name': screen.get('_name'), 'mode': screen.get('_spdisplays_resolution')} for card in cards for screen in card.get('spdisplays_ndrvs', [])],
    }


# ------------------------------------------------------------------------- Windows

# One start of PowerShell for everything, because starting it is the slow part. Try-Get gives $null for what is missing.
WINDOWS_SCRIPT = r'''
function Try-Get([scriptblock]$read) { try { & $read } catch { $null } }
function Get-Day($date) { if ($date) { ([datetime]$date).ToString('yyyy-MM-dd') } }
$computer = Try-Get { Get-CimInstance Win32_ComputerSystem }
$bios = Try-Get { Get-CimInstance Win32_BIOS }
$processors = @(Try-Get { Get-CimInstance Win32_Processor })
$system = Try-Get { Get-CimInstance Win32_OperatingSystem }
$version = Try-Get { Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion' }
$video = @(Try-Get { Get-CimInstance Win32_VideoController })
$battery = Try-Get { Get-CimInstance Win32_Battery | Select-Object -First 1 }
$route = Try-Get { Get-NetRoute -DestinationPrefix '0.0.0.0/0' | Sort-Object { $_.RouteMetric + $_.InterfaceMetric } | Select-Object -First 1 }
$adapter = if ($route) { Try-Get { Get-NetAdapter -InterfaceIndex $route.InterfaceIndex } }
$connection = $null
if ($route) {
    $connection = @{
        interface = [string]$route.InterfaceAlias; gateway = [string]$route.NextHop
        kind = if ($adapter) { switch ([string]$adapter.PhysicalMediaType) { 'Native 802.11' { 'Wi-Fi' } '802.3' { 'Ethernet' } default { $null } } }
        mac = if ($adapter) { ([string]$adapter.MacAddress).Replace('-', ':').ToLower() }
        speed = if ($adapter -and $adapter.Speed) { [int64]($adapter.Speed / 1000000) }
        dns = @(Try-Get { (Get-DnsClientServerAddress -InterfaceIndex $route.InterfaceIndex).ServerAddresses } | Where-Object { $_ } | ForEach-Object { [string]$_ })
    }
}
$profiles = @(Try-Get { Get-NetFirewallProfile -PolicyStore ActiveStore } | Where-Object { $_ })
$volume = Try-Get { Get-CimInstance -Namespace root\cimv2\Security\MicrosoftVolumeEncryption Win32_EncryptableVolume -Filter "DriveLetter='$($env:SystemDrive)'" }
$load = Try-Get { ($processors | Measure-Object LoadPercentage -Average).Average }
ConvertTo-Json -Compress -Depth 4 @{
    cpu = if ($null -ne $load) { [int]$load }
    hardware = @{
        manufacturer = [string]$computer.Manufacturer; model = [string]$computer.Model; serial = [string]$bios.SerialNumber
        chip = [string]($processors | Select-Object -First 1).Name; cores = [int]($processors | Measure-Object NumberOfCores -Sum).Sum
        graphics = @($video | Where-Object { $_.Name } | ForEach-Object { [string]$_.Name })
        firmware = ("$($bios.SMBIOSBIOSVersion) $(Get-Day $bios.ReleaseDate)").Trim()
    }
    software = @{
        edition = [string]$system.Caption; release = [string]$version.DisplayVersion; build = "$($version.CurrentBuildNumber).$($version.UBR)"
        installed = Get-Day $system.InstallDate; language = Try-Get { [string](Get-WinSystemLocale).Name }; timezone = Try-Get { [string](Get-TimeZone).Id }
        domain = if ($computer.PartOfDomain) { [string]$computer.Domain }
        updated = Try-Get { Get-Day (Get-HotFix | Where-Object { $_.InstalledOn } | Sort-Object InstalledOn | Select-Object -Last 1).InstalledOn }
        restart = (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired') -or (Test-Path 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending')
    }
    security = @{
        encrypted = if ($volume -and $volume.ProtectionStatus -in 0, 1) { $volume.ProtectionStatus -eq 1 }
        firewall = if ($profiles.Count) { @($profiles | Where-Object { [string]$_.Enabled -ne 'True' }).Count -eq 0 }
        secure_boot = Try-Get { [bool](Confirm-SecureBootUEFI) }
        tpm = Try-Get { [bool](Get-Tpm).TpmReady }
        antivirus = @(Try-Get { Get-CimInstance -Namespace root\SecurityCenter2 AntiVirusProduct } | Where-Object { $_ } | ForEach-Object { [string]$_.displayName } | Sort-Object -Unique)
        realtime = Try-Get { [bool](Get-MpComputerStatus).RealTimeProtectionEnabled }
    }
    connection = $connection
    battery = if ($battery) { @{ level = [int]$battery.EstimatedChargeRemaining; charging = [int]$battery.BatteryStatus -ne 1 } }
    displays = @($video | Where-Object { $_.CurrentHorizontalResolution } | ForEach-Object { @{ name = [string]$_.Name; mode = "$($_.CurrentHorizontalResolution) x $($_.CurrentVerticalResolution) @ $($_.CurrentRefreshRate) Hz" } })
}
'''


def _windows() -> dict:
    found = powershell(WINDOWS_SCRIPT, timeout=45) or {}
    hardware = found.get('hardware') or {}
    for name in ('manufacturer', 'model', 'serial', 'firmware'):
        hardware[name] = _real(hardware.get(name))
    maker = f"{hardware['manufacturer']} {hardware['model']}"
    if re.search(r'VMware|VirtualBox|Virtual Machine|KVM|QEMU|Xen|Parallels', maker):
        hardware['virtual'] = 'Yes'
    security = found.get('security') or {}
    if any('Defender' not in name for name in security.get('antivirus') or []):
        security['realtime'] = None  # Defender steps back for another antivirus, which is no fault
    return found


# ---------------------------------------------------------------------------- All

UNIX = {
    'load': _load,
    'hardware': _linux_hardware if LINUX else _mac_hardware, 'software': _linux_software if LINUX else _mac_software,
    'security': _linux_security if LINUX else _mac_security, 'connection': _linux_connection if LINUX else _mac_connection,
    'battery': _linux_battery if LINUX else _mac_battery, 'displays': _linux_displays if LINUX else _mac_displays,
}


def details() -> dict:
    found = {}
    for name, read in ({'all': _windows} if WINDOWS else UNIX).items():
        try:
            value = read()
        except Exception as error:  # the rest of the overview is worth more than this part
            log.warning('Overview, %s: %s', name, error)
            continue
        if name == 'all':
            found.update(value)
        elif name == 'displays' and MACOS:  # the same tool also knows the graphics card
            found.setdefault('hardware', {})['graphics'] = value['graphics']
            found['displays'] = value['displays']
        else:
            found[name] = value
    found['agent'] = read_versions()[0]
    return found
