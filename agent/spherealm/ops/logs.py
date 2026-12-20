"""Logs: Event Viewer on Windows, journal and /var/log on Linux, unified log and log files on a Mac."""
import gzip
import os
import subprocess
from collections import deque

from ..paths import LINUX, MACOS, WINDOWS
from ..shell import OpError, as_list, environment, powershell, run, succeeds

FOLDERS = ('/var/log', '/Library/Logs') if MACOS else ('/var/log',)
BINARY = ('wtmp', 'btmp', 'lastlog', 'faillog')
MAX_FILE = 64 * 1024 * 1024  # only the end of larger files is looked at


def sources() -> list:
    if WINDOWS:
        names = as_list(powershell('ConvertTo-Json -Compress @(Get-WinEvent -ListLog * -ErrorAction SilentlyContinue | Where-Object RecordCount -gt 0 | ForEach-Object LogName)'))
        first = ['System', 'Application', 'Security', 'Setup']
        names.sort(key=lambda name: (first.index(name) if name in first else len(first), name.lower()))
        return [{'id': f'event:{name}', 'label': name, 'group': 'Windows logs' if name in first else 'Applications and services'} for name in names]
    result = []
    if LINUX and succeeds('journalctl', '-n', '0'):
        result.append({'id': 'journal', 'label': 'System journal', 'group': 'System'})
    if MACOS:
        result.append({'id': 'unified', 'label': 'System log (last 10 minutes)', 'group': 'System'})
    for folder in FOLDERS:
        found = []
        for parent, folders, names in os.walk(folder):
            folders[:] = [name for name in folders if name != 'journal']
            for name in names:
                path = os.path.join(parent, name)
                if name not in BINARY and not name.endswith(('.xz', '.bz2', '.zst', '.tracev3', '.asl')) and os.path.isfile(path):
                    found.append({'id': f'file:{path}', 'label': os.path.relpath(path, folder), 'group': folder})
        result += sorted(found, key=lambda source: source['label'].lower())[:2000]
    return result


def _tail(stream, lines: int, text: str) -> list:
    wanted = text.lower()
    kept = deque(maxlen=lines)
    for raw in stream:
        line = raw.decode('utf-8', 'replace').rstrip('\r\n') if isinstance(raw, bytes) else raw
        if wanted in line.lower():
            kept.append(line[:4000])
    return list(kept)


def read(source: str, lines: int = 500, text: str = '', errors: bool = False) -> dict:
    lines = max(1, min(int(lines), 5000))
    kind, _, name = source.partition(':')
    if kind == 'event' and WINDOWS:
        return {'entries': as_list(powershell(r'''
$filter = @{ LogName = $in.log }
if ($in.errors) { $filter.Level = 1, 2 }
$events = Get-WinEvent -FilterHashtable $filter -MaxEvents $(if ($in.text) { 5000 } else { $in.lines }) -ErrorAction SilentlyContinue
ConvertTo-Json -Compress @($events | ForEach-Object {
    $message = "$($_.Message)"
    if (-not $in.text -or $message.IndexOf($in.text, [StringComparison]::OrdinalIgnoreCase) -ge 0 -or $_.ProviderName.IndexOf($in.text, [StringComparison]::OrdinalIgnoreCase) -ge 0) {
        @{ time = $_.TimeCreated.ToString('yyyy-MM-dd HH:mm:ss'); level = "$($_.LevelDisplayName)"; severity = [int]$_.Level; source = $_.ProviderName; id = $_.Id
           message = $message.Substring(0, [math]::Min(4000, $message.Length)) } }
} | Select-Object -First $in.lines)''', timeout=90, log=name, lines=lines, text=text, errors=bool(errors)))}
    if source == 'journal' and LINUX:
        output = run('journalctl', '--no-pager', '-o', 'short-iso', '-n', str(lines if not text else 20000),
                     *(('-p', 'err') if errors else ()), timeout=60)
        return {'lines': _tail(output.splitlines(), lines, text)}
    if source == 'unified' and MACOS:
        command = ['/usr/bin/log', 'show', '--last', '10m', '--style', 'compact']
        if errors:
            command += ['--predicate', 'messageType == error OR messageType == fault']
        with subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, env=environment()) as process:
            return {'lines': _tail(process.stdout, lines, text)}
    if kind == 'file' and not WINDOWS:
        path = os.path.realpath(name)
        if not any(path.startswith(os.path.realpath(folder) + os.sep) for folder in FOLDERS) or not os.path.isfile(path):
            raise OpError('This is not a log file.')
        with (gzip.open(path) if path.endswith('.gz') else open(path, 'rb')) as file:
            if not path.endswith('.gz') and os.path.getsize(path) > MAX_FILE:
                file.seek(-MAX_FILE, os.SEEK_END)
                file.readline()
            found = _tail(file, lines, text)
        if errors:
            found = [line for line in found if any(word in line.lower() for word in ('error', 'fail', 'crit', 'fatal', 'panic'))]
        return {'lines': found}
    raise OpError('Unknown log.')


OPS = {'log.sources': sources, 'log.read': read}
