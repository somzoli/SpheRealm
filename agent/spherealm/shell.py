"""Running the tools of the operating system. Arguments are never put together into a command line."""
import base64
import json
import os
import subprocess
import tempfile

from .paths import WINDOWS


class OpError(Exception):
    """A problem the administrator has to see."""


FLAGS = {'creationflags': subprocess.CREATE_NO_WINDOW} if WINDOWS else {}


def environment() -> dict:
    if WINDOWS:
        return dict(os.environ)
    path = '/usr/sbin:/usr/bin:/sbin:/bin:/usr/local/sbin:/usr/local/bin'
    return {**os.environ, 'LC_ALL': 'C.UTF-8' if not os.path.exists('/System/Library') else 'en_US.UTF-8', 'PATH': path}


def run(*command: str, timeout: float = 30, data: bytes = None, check: bool = True) -> str:
    """Output of a program. Fails with what the program said."""
    try:
        result = subprocess.run(
            command, **({'stdin': subprocess.DEVNULL} if data is None else {'input': data}), capture_output=True,
            timeout=timeout, env=environment(), **FLAGS,
        )
    except FileNotFoundError:
        raise OpError(f'{command[0]} is not installed on this computer.') from None
    except subprocess.TimeoutExpired:
        raise OpError(f'{command[0]} did not finish in {timeout:.0f} seconds.') from None
    output = result.stdout.decode('utf-8', 'replace')
    if check and result.returncode:
        problem = result.stderr.decode('utf-8', 'replace').strip() or output.strip()
        raise OpError(problem[-2000:] or f'{command[0]} failed ({result.returncode}).')
    return output


def launch(*command: str, timeout: float = 30) -> None:
    """For a program that goes on in the background: with run() its other half would keep the output open, and nobody would get an answer."""
    with tempfile.TemporaryFile() as output:
        try:
            code = subprocess.run(command, stdin=subprocess.DEVNULL, stdout=output, stderr=output, timeout=timeout, env=environment(), **FLAGS).returncode
        except FileNotFoundError:
            raise OpError(f'{command[0]} is not installed on this computer.') from None
        except subprocess.TimeoutExpired:
            raise OpError(f'{command[0]} did not finish in {timeout:.0f} seconds.') from None
        if code:
            output.seek(0)
            raise OpError(output.read().decode('utf-8', 'replace').strip()[-2000:] or f'{command[0]} failed ({code}).')


def succeeds(*command: str) -> bool:
    try:
        return subprocess.run(command, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                              timeout=15, env=environment(), **FLAGS).returncode == 0
    except (OSError, subprocess.TimeoutExpired):
        return False


PROLOGUE = '''$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding $false
$OutputEncoding = [Console]::OutputEncoding
$in = [Console]::In.ReadToEnd() | ConvertFrom-Json
try {
'''
# Without the last line PowerShell ends with 1 if the last command found nothing, even with -ErrorAction SilentlyContinue.
EPILOGUE = '''
} catch { [Console]::Error.WriteLine($_.Exception.Message); exit 1 }
exit 0
'''


def powershell(script: str, /, timeout: float = 60, **args):
    """Result of a script as JSON. The arguments are in $in, read from the standard input, so they cannot become part of the script."""
    encoded = base64.b64encode((PROLOGUE + script + EPILOGUE).encode('utf-16-le')).decode()
    output = run(
        'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', encoded,
        timeout=timeout, data=json.dumps(args).encode('ascii'),
    ).strip()
    return json.loads(output) if output else None


def as_list(value) -> list:
    """PowerShell gives a single object instead of a list of one."""
    return value if isinstance(value, list) else [] if value is None else [value]
