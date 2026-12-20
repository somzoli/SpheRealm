"""Installing the agent as a service: systemd, launchd or the Task Scheduler of Windows."""
import json
import os
import shutil
import socket
import sys
from pathlib import Path

from .api import Api, ApiError
from .ops.system import os_name
from .paths import BASE, CONFIG, DATA, LINUX, MACOS, PUBLIC, WINDOWS, load_config, save_config, write
from .shell import OpError, powershell, run, succeeds
from .update import install_runner

UNIT = Path('/etc/systemd/system/spherealm-agent.service')
PLIST = Path('/Library/LaunchDaemons/hu.spherealm.agent.plist')
TASK = 'SpheRealm Agent'


def install(package: str) -> int:
    try:
        _install(Path(package))
    except (ApiError, OpError, OSError) as error:
        print(f'The agent was not installed: {error}', file=sys.stderr)
        return 1
    print('The agent is installed and running.')
    return 0


def _install(package: Path) -> None:
    settings = json.loads((package / 'config.json').read_text(encoding='utf-8'))
    _stop()
    DATA.mkdir(exist_ok=True)
    PUBLIC.mkdir(exist_ok=True)
    if WINDOWS:
        # Only the system and the administrators (their numbers are the same in every language).
        run('icacls.exe', str(DATA), '/inheritance:r', '/grant', '*S-1-5-18:(OI)(CI)F', '/grant', '*S-1-5-32-544:(OI)(CI)F')
    else:
        DATA.chmod(0o700)
    if not _is_enrolled(settings):
        answer = Api(settings).post('enroll', {
            'token': settings['token'], 'hostname': socket.gethostname(), 'os': os_name(), 'target': settings['target'],
        }, signed=False)
        save_config({'server': settings['server'], 'ca': settings.get('ca'), 'notice': settings.get('notice'),
                     'agent': answer['agent'], 'secret': answer['secret']})
        print(f"Enrolled as {answer['name']}.")
    for name in ('previous', 'trying', 'failed'):
        (BASE / name).unlink(missing_ok=True)
    write(BASE / 'current', (package / 'versions').read_text(encoding='utf-8').strip() + '\n')
    install_runner()
    _start()


def _is_enrolled(settings: dict) -> bool:
    """Installing over a working agent keeps its identity."""
    if not CONFIG.exists():
        return False
    try:
        config = {**load_config(), 'server': settings['server'], 'ca': settings.get('ca')}
        Api(config).post('check-in', {'hostname': socket.gethostname(), 'os': os_name(), 'agent': 'installing', 'python': 'installing'})
    except (ApiError, KeyError, ValueError):
        return False
    save_config(config)
    return True


def _start() -> None:
    if LINUX:
        write(UNIT, f'''[Unit]
Description=SpheRealm agent (remote management)
After=network-online.target
Wants=network-online.target

[Service]
ExecStart=/bin/sh {BASE}/run.sh
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target
''')
        run('systemctl', 'daemon-reload')
        run('systemctl', 'enable', UNIT.name)
        run('systemctl', 'restart', UNIT.name)
    elif MACOS:
        write(PLIST, f'''<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
    <key>Label</key><string>{PLIST.stem}</string>
    <key>ProgramArguments</key><array><string>/bin/sh</string><string>{BASE}/run.sh</string></array>
    <key>RunAtLoad</key><true/>
    <key>KeepAlive</key><true/>
</dict></plist>
''')
        run('launchctl', 'enable', f'system/{PLIST.stem}')
        run('launchctl', 'bootstrap', 'system', str(PLIST))
    else:
        powershell('''$action = New-ScheduledTaskAction -Execute powershell.exe -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$($in.script)`""
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1)
$principal = New-ScheduledTaskPrincipal -UserId 'S-1-5-18' -LogonType ServiceAccount -RunLevel Highest
Register-ScheduledTask -TaskName $in.task -Action $action -Trigger (New-ScheduledTaskTrigger -AtStartup) -Settings $settings -Principal $principal -Force | Out-Null
Start-ScheduledTask -TaskName $in.task''', task=TASK, script=str(BASE / 'run.ps1'))


def _stop() -> None:
    if LINUX and UNIT.exists():
        run('systemctl', 'stop', UNIT.name, check=False)
    elif MACOS and succeeds('launchctl', 'print', f'system/{PLIST.stem}'):
        run('launchctl', 'bootout', f'system/{PLIST.stem}', check=False)
    elif WINDOWS:
        # Ending the task leaves the Python it started, so that is ended by its place on the disk.
        powershell('''Stop-ScheduledTask -TaskName $in.task -ErrorAction SilentlyContinue
Get-Process -Name python, pythonw -ErrorAction SilentlyContinue | Where-Object { $_.Id -ne $in.self -and $_.Path -like "$($in.base)\\runtimes\\*" } | Stop-Process -Force''',
                   task=TASK, base=str(BASE), self=os.getpid())


def uninstall() -> int:
    _stop()
    if LINUX:
        run('systemctl', 'disable', UNIT.name, check=False)
        UNIT.unlink(missing_ok=True)
        run('systemctl', 'daemon-reload', check=False)
    elif MACOS:
        PLIST.unlink(missing_ok=True)
    else:
        powershell('Unregister-ScheduledTask -TaskName $in.task -Confirm:$false -ErrorAction SilentlyContinue', task=TASK)
    # On Windows the running Python cannot be deleted: install.ps1 removes the folder.
    if not WINDOWS:
        shutil.rmtree(BASE, ignore_errors=True)
    print('The agent is removed. Remove it in the panel too.')
    return 0
