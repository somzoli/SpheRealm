"""Processes: list, end, pause, continue, priority."""
import os
import signal

from ..paths import LINUX, WINDOWS
from ..shell import OpError, as_list, powershell, run

PRIORITIES = {'low': (10, 'BelowNormal'), 'normal': (0, 'Normal'), 'high': (-10, 'High')}


def listing() -> list:
    if WINDOWS:
        return as_list(powershell(r'''
$cpus = [Environment]::ProcessorCount
$before = @{}; Get-Process | ForEach-Object { $before[$_.Id] = $_.CPU }
Start-Sleep -Milliseconds 500
$details = @{}; Get-CimInstance Win32_Process | ForEach-Object { $details[[int]$_.ProcessId] = $_ }
ConvertTo-Json -Compress @(Get-Process -IncludeUserName | ForEach-Object {
    $d = $details[$_.Id]
    $cpu = if ($null -ne $_.CPU -and $null -ne $before[$_.Id]) { [math]::Max(0, [math]::Round(($_.CPU - $before[$_.Id]) / 0.5 / $cpus * 100, 1)) } else { 0 }
    @{ pid = $_.Id; parent = [int]$d.ParentProcessId; name = $_.ProcessName; user = $_.UserName; cpu = $cpu; memory = $_.WorkingSet64
       state = $(if ($_.Responding -eq $false) { 'Not responding' } else { 'Running' }); priority = "$($_.PriorityClass)"; command = "$($d.CommandLine)" }
})'''))
    user = 'user:32' if LINUX else 'user'
    rows = []
    columns = ('pid', 'ppid', user, 'pcpu', 'rss', 'nice', 'stat', 'comm')
    commands = {}
    for line in run('ps', '-axww', '-o', 'pid=', '-o', 'args=').splitlines():
        pid, _, command = line.strip().partition(' ')
        commands[pid] = command.strip()
    states = {'R': 'Running', 'T': 'Paused', 'Z': 'Zombie', 'D': 'Waiting for disk', 'U': 'Waiting for disk'}
    for line in run('ps', '-axww', *(part for column in columns for part in ('-o', f'{column}='))).splitlines():
        fields = line.split(None, 7)
        if len(fields) < 8:
            continue
        pid, parent, owner, cpu, rss, nice, state, name = fields
        rows.append({
            'pid': int(pid), 'parent': int(parent), 'name': os.path.basename(name), 'user': owner,
            'cpu': float(cpu.replace(',', '.')), 'memory': int(rss) * 1024, 'state': states.get(state[0], 'Sleeping'),
            'priority': nice, 'command': commands.get(pid, name),
        })
    return rows


def _target(pid) -> int:
    pid = int(pid)
    if pid <= (4 if WINDOWS else 1):
        raise OpError('This process belongs to the operating system.')
    if pid in (os.getpid(), os.getppid()):
        raise OpError('This is the agent itself.')
    return pid


def _signal(pid: int, number: int) -> None:
    try:
        os.kill(pid, number)
    except ProcessLookupError:
        raise OpError('The process does not exist any more.') from None
    except PermissionError:
        raise OpError('The operating system protects this process.') from None


def end(pid, force: bool = False) -> None:
    pid = _target(pid)
    if WINDOWS:
        # Programs without a window cannot be asked to leave, so Windows only has the hard way.
        powershell('Stop-Process -Id $in.pid -Force', pid=pid)
    else:
        _signal(pid, signal.SIGKILL if force else signal.SIGTERM)


def pause(pid, resume: bool = False) -> None:
    pid = _target(pid)
    if WINDOWS:
        powershell(r'''
Add-Type -Namespace SpheRealm -Name Native -MemberDefinition '[DllImport("ntdll.dll")] public static extern int NtSuspendProcess(IntPtr h); [DllImport("ntdll.dll")] public static extern int NtResumeProcess(IntPtr h);'
$handle = (Get-Process -Id $in.pid).Handle
$code = if ($in.resume) { [SpheRealm.Native]::NtResumeProcess($handle) } else { [SpheRealm.Native]::NtSuspendProcess($handle) }
if ($code -ne 0) { throw "Windows refused it ($code)." }''', pid=pid, resume=bool(resume))
    else:
        _signal(pid, signal.SIGCONT if resume else signal.SIGSTOP)


def priority(pid, level: str) -> None:
    pid = _target(pid)
    if level not in PRIORITIES:
        raise OpError('Unknown priority.')
    nice, name = PRIORITIES[level]
    if WINDOWS:
        powershell('(Get-Process -Id $in.pid).PriorityClass = $in.level', pid=pid, level=name)
    else:
        try:
            os.setpriority(os.PRIO_PROCESS, pid, nice)
        except OSError as error:
            raise OpError(error.strerror) from None


OPS = {'process.list': listing, 'process.end': end, 'process.pause': pause, 'process.priority': priority}
