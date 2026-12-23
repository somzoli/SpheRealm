"""What computer this is, and turning it off."""
import os
import platform
import re
import shutil
import socket
import time

from ..paths import LINUX, MACOS, WINDOWS
from ..shell import OpError, as_list, launch, powershell, run
from .details import details


def os_name() -> str:
    if LINUX:
        try:
            with open('/etc/os-release', encoding='utf-8') as file:
                found = re.search(r'^PRETTY_NAME="?([^"\n]+)', file.read(), re.M)
            return found.group(1) if found else 'Linux'
        except OSError:
            return 'Linux'
    if MACOS:
        return f'macOS {platform.mac_ver()[0]}'
    return f'Windows {platform.release()} ({platform.version()})'


def addresses() -> list:
    """The address used to reach the network. Nothing is sent: connecting UDP only chooses a route."""
    found = []
    for family, target in ((socket.AF_INET, '192.0.2.1'), (socket.AF_INET6, '2001:db8::1')):
        try:
            with socket.socket(family, socket.SOCK_DGRAM) as probe:
                probe.connect((target, 9))
                found.append(probe.getsockname()[0])
        except OSError:
            pass
    return found


def disks() -> list:
    if WINDOWS:
        places = [f'{letter}:\\' for letter in 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' if os.path.exists(f'{letter}:\\')]
    elif LINUX:
        with open('/proc/mounts', encoding='utf-8') as file:
            mounts = [line.split() for line in file]
        seen = {}
        for device, place, kind, *_ in mounts:
            if (device.startswith('/dev/') and not device.startswith('/dev/loop')) or place == '/':
                seen.setdefault(device, place.encode().decode('unicode_escape'))
        places = list(seen.values())
    else:
        volumes = [f'/Volumes/{name}' for name in os.listdir('/Volumes')]
        places = ['/'] + [place for place in volumes if os.path.ismount(place)]
    result = []
    for place in places:
        try:
            usage = shutil.disk_usage(place)
        except OSError:
            continue
        if usage.total:
            result.append({'path': place, 'total': usage.total, 'used': usage.total - usage.free})
    return result


def memory_and_uptime() -> tuple:
    """(total, used, seconds since the start)"""
    if LINUX:
        with open('/proc/meminfo', encoding='utf-8') as file:
            info = {name: int(value.split()[0]) * 1024 for name, value in (line.split(':') for line in file)}
        with open('/proc/uptime', encoding='utf-8') as file:
            uptime = float(file.read().split()[0])
        return info['MemTotal'], info['MemTotal'] - info.get('MemAvailable', info['MemFree']), uptime
    if MACOS:
        total = int(run('sysctl', '-n', 'hw.memsize'))
        stat = run('vm_stat')
        page = int(re.search(r'page size of (\d+)', stat).group(1))
        pages = {name: int(count) for name, count in re.findall(r'^(.+?):\s+(\d+)\.', stat, re.M)}
        used = sum(pages.get(name, 0) for name in ('Pages active', 'Pages wired down', 'Pages occupied by compressor')) * page
        boot = int(re.search(r'sec = (\d+)', run('sysctl', '-n', 'kern.boottime')).group(1))
        return total, used, time.time() - boot
    import ctypes

    class Status(ctypes.Structure):
        _fields_ = [('length', ctypes.c_ulong), ('load', ctypes.c_ulong)] + [
            (name, ctypes.c_ulonglong) for name in ('total', 'free', 'total_page', 'free_page', 'total_virtual', 'free_virtual', 'extended')]

    status = Status(length=ctypes.sizeof(Status))
    ctypes.windll.kernel32.GlobalMemoryStatusEx(ctypes.byref(status))
    ctypes.windll.kernel32.GetTickCount64.restype = ctypes.c_ulonglong
    return status.total, status.total - status.free, ctypes.windll.kernel32.GetTickCount64() / 1000


def users() -> list:
    if WINDOWS:
        return [name for name in as_list(powershell(
            "ConvertTo-Json @(Get-Process -Name explorer -IncludeUserName -ErrorAction SilentlyContinue | ForEach-Object UserName | Sort-Object -Unique)"
        )) if name]
    return sorted({line.split()[0] for line in run('who', check=False).splitlines() if line.strip()})


def info() -> dict:
    total, used, uptime = memory_and_uptime()
    return {
        'hostname': socket.gethostname(), 'os': os_name(), 'kernel': platform.release(), 'arch': platform.machine(),
        'cpus': os.cpu_count(), 'memory_total': total, 'memory_used': used, 'uptime': int(uptime),
        'addresses': addresses(), 'disks': disks(), 'users': users(), **details(),
    }


def power(action: str) -> None:
    if action not in ('restart', 'shutdown'):
        raise OpError('Unknown action.')
    if WINDOWS:
        run('shutdown.exe', '/r' if action == 'restart' else '/s', '/f', '/t', '5')
    elif MACOS:
        # In the background after a few seconds, so the answer gets out. The shortest delay of shutdown itself is a minute on older versions.
        launch('/bin/sh', '-c', '(sleep 3; exec shutdown "$0" now) &', '-r' if action == 'restart' else '-h')
    else:
        # Since version 257 of systemd a program of a user can also hold up the administrator. The panel has asked already.
        run('systemctl', '--no-block', '--ignore-inhibitors', 'reboot' if action == 'restart' else 'poweroff')


OPS = {'system.info': info, 'system.power': power}
