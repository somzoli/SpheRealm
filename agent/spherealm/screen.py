"""Remote control: the side of the agent.

A service has no desktop, so a helper (remote/helper.py) runs in the session of the user. It
connects back to a port of this computer that only it knows, sends the picture, and gets the
keyboard and the mouse. Both directions: length (4 bytes), then the message.
"""
import asyncio
import hmac
import json
import logging
import os
import secrets
import struct
import time
from xml.sax.saxutils import escape

from . import notice
from .paths import DATA, LINUX, MACOS, PUBLIC, WINDOWS, write
from .shell import OpError, run

log = logging.getLogger('screen')
MAX_MESSAGE = 4 * 1024 * 1024
START = 20  # seconds the helper has to connect


async def read_message(reader) -> bytes:
    length, = struct.unpack('>I', await reader.readexactly(4))
    if length > MAX_MESSAGE:
        raise ValueError('The message is too long')
    return await reader.readexactly(length)


class Final(Exception):
    """The user of the computer does not want it, so it is not tried again by itself."""


class Screen:
    """The screen one administrator looks at. send(bytes) passes a message to the browser."""

    def __init__(self, send):
        self.send = send
        self.writer = None
        self.task = None
        self.view = {}

    def start(self, **view) -> None:
        self.view = view
        if self.task is None or self.task.done():
            self.task = asyncio.ensure_future(self._run())
        else:
            self.input([{'t': 'view', **view}])

    def input(self, events: list) -> None:
        for event in events:
            if isinstance(event, dict) and event.get('t') == 'view':
                self.view = {key: event.get(key) for key in ('display', 'quality')}
        if self.writer and not self.writer.is_closing():
            data = json.dumps(events).encode()
            self.writer.write(struct.pack('>I', len(data)) + data)

    async def stop(self) -> None:
        if self.task:
            self.task.cancel()
            await asyncio.gather(self.task, return_exceptions=True)
            self.task = None

    async def _run(self) -> None:
        last = None
        while True:
            started = time.monotonic()
            final = False
            problem = 'The screen is not available any more.'
            try:
                problem = await self._once() or problem
            except Final as error:
                problem, final = str(error), True
            except (OpError, OSError, ValueError, asyncio.TimeoutError) as error:
                problem = str(error) or 'The program that shows the screen did not start.'
            except Exception as error:
                log.exception('Screen')
                problem = f'{type(error).__name__}: {error}'
            # Somebody may have logged in or out: the other session needs another helper.
            lasted = time.monotonic() - started
            if final or lasted < 5 or (problem == last and lasted < 30):
                log.warning('%s', problem)
                # The page opens a terminal instead, where there is one.
                await self.send(b'\0' + json.dumps({'error': problem, **({'terminal': True} if LINUX else {})}).encode())
                return
            last = problem
            await asyncio.sleep(1)

    async def _once(self) -> str:
        """Returns what the helper said when it gave up."""
        connected = asyncio.get_running_loop().create_future()
        token = secrets.token_hex(32)

        async def accept(reader, writer):
            try:
                given = await asyncio.wait_for(read_message(reader), 5)
            except (OSError, ValueError, EOFError, asyncio.TimeoutError):
                given = b''
            if hmac.compare_digest(given, token.encode()) and not connected.done():
                connected.set_result((reader, writer))
            else:
                writer.close()

        server = await asyncio.start_server(accept, '127.0.0.1', 0)
        helper = None
        try:
            port = server.sockets[0].getsockname()[1]
            desktop = await asyncio.to_thread(find_desktop)
            helper = Helper(desktop, {'port': port, 'token': token, 'view': self.view})
            await asyncio.to_thread(helper.start)
            reader, self.writer = await asyncio.wait_for(connected, START)
            helper.forget_token()
            problem, final = '', False
            while True:
                try:
                    data = await read_message(reader)
                except (asyncio.IncompleteReadError, ConnectionError):
                    if final:
                        raise Final(problem) from None
                    return problem
                if data[:1] == b'\0':
                    message = json.loads(data[1:])
                    problem, final = message.get('error', ''), message.get('final', False)
                    if problem:
                        continue  # told by _run(), when the helper has ended
                await self.send(data)
        finally:
            server.close()
            if self.writer:
                self.writer.close()  # the helper ends with the connection
                self.writer = None
            if helper:
                await asyncio.shield(asyncio.to_thread(helper.clean))


def clean_up() -> None:
    """What an agent that was stopped left behind."""
    for folder, pattern in ((DATA, 'screen-*.json'), (PUBLIC, 'screen-*.json'), (PUBLIC, 'hu.spherealm.screen.*.plist')):
        for file in folder.glob(pattern):
            file.unlink(missing_ok=True)


def find_desktop() -> dict:
    """The session to show. Fails with what the administrator can do instead."""
    if WINDOWS:
        import ctypes
        console = ctypes.windll.kernel32.WTSGetActiveConsoleSessionId() & 0xFFFFFFFF
        active = [desktop['id'] for desktop in notice.desktops()]
        # With nobody logged in the console shows the login screen.
        return {'id': active[0] if active and console not in active else console}
    found = notice.desktops()
    if not found:
        raise OpError('Nobody is logged in on the screen of this Mac, and its login screen cannot be shown. Use the terminal or Desktop (VNC).' if MACOS
                      else 'Nobody is logged in to a graphical desktop of this computer.')
    if LINUX:
        # Xorg first: with Wayland the user may have to allow it.
        return min(found, key=lambda desktop: is_wayland(desktop['variables']))
    return found[0]


def no_desktop() -> str:
    """Why a terminal has to be used on this computer instead of its screen, or nothing."""
    if LINUX:
        try:
            find_desktop()
        except OpError as error:
            return str(error)
    return ''


def is_wayland(variables: dict) -> bool:
    return bool(variables.get('WAYLAND_DISPLAY')) or variables.get('XDG_SESSION_TYPE') == 'wayland'


class Helper:
    def __init__(self, desktop: dict, order: dict):
        self.desktop, self.order = desktop, order
        # Never the same twice: the end of one helper must not end the next one.
        unique = secrets.token_hex(8)
        self.name = f'hu.spherealm.screen.{unique}'
        # The folder of the data is closed to users; on Windows the helper belongs to the system.
        self.file = (DATA if WINDOWS else PUBLIC) / f'screen-{unique}.json'
        self.plist = PUBLIC / f'{self.name}.plist'
        self.process = None

    def command(self) -> list:
        return notice.command('screen', str(self.file))

    def start(self) -> None:
        PUBLIC.mkdir(exist_ok=True)
        write(self.file, '', 0o600)
        as_root = not WINDOWS and os.geteuid() == 0
        if as_root:
            os.chown(self.file, self.desktop['uid'], -1)
        with open(self.file, 'w', encoding='utf-8') as file:  # only now, so nobody else could read it
            json.dump(self.order, file)
        if MACOS and as_root:
            self._launch_agent()
        else:
            self.process = notice.start(self.desktop, self.command(), system=True)

    def _launch_agent(self) -> None:
        """As a job of the user: then macOS asks for the permissions of SpheRealmAgent, not of /bin/sh."""
        arguments = ''.join(f'<string>{escape(part)}</string>' for part in self.command())
        write(self.plist, f'''<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
    <key>Label</key><string>{self.name}</string>
    <key>ProgramArguments</key><array>{arguments}</array>
    <key>RunAtLoad</key><true/>
    <key>ProcessType</key><string>Interactive</string>
</dict></plist>
''')
        domain = f"gui/{self.desktop['uid']}"
        run('launchctl', 'bootstrap', domain, str(self.plist))

    def forget_token(self) -> None:
        self.file.unlink(missing_ok=True)

    def clean(self) -> None:
        self.forget_token()
        if self.plist.exists():
            time.sleep(0.5)  # to let go of the keys that are still pressed
            run('launchctl', 'bootout', f"gui/{self.desktop['uid']}/{self.name}", check=False)
            self.plist.unlink(missing_ok=True)
        for _ in range(30):
            if self.process is None or not notice.is_running(self.process):
                return
            time.sleep(0.1)
        log.warning('The helper did not end')


def secure_attention() -> None:
    """Ctrl+Alt+Del. Windows only takes it from a service, and only if a policy allows it."""
    if not WINDOWS:
        raise OpError('Only Windows has this.')
    import ctypes
    import winreg
    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, r'SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System') as key:
            allowed = winreg.QueryValueEx(key, 'SoftwareSASGeneration')[0]
    except OSError:
        allowed = 0
    if not allowed & 1:
        raise OpError('Windows does not allow this. Turn on the policy "Disable or enable software Secure Attention Sequence" for services '
                      '(Computer Configuration, Administrative Templates, Windows Components, Windows Logon Options).')
    ctypes.WinDLL('sas').SendSAS(False)
