"""The notice on the screen of the computer while somebody uses its files, screen or terminal.

The agent writes who is connected into notice.json and starts one window for every user who is
logged in. The window belongs to that user, so it does not close by itself only when the file says
so: it also disappears when the agent stops refreshing the file.

On Linux the terminals people are logged in on get it as a line of text.
"""
import json
import logging
import os
import re
import struct
import subprocess
import sys
import time
from pathlib import Path
from xml.sax.saxutils import escape

from .paths import LINUX, MACOS, NOTICE, PUBLIC, VERSION_DIR, WINDOWS, write
from .shell import OpError, run

log = logging.getLogger('notice')
REFRESH = 4  # seconds
STALE = 20


# ------------------------------------------------------------------ Side of the agent

class Notice:
    def __init__(self):
        self.windows = {}  # desktop session => process
        self.notified = {}  # desktop session without a window => who was told there
        self.told = {}  # terminal => who was told there
        self.own = set()  # terminals of the administrators themselves

    def update(self, people: list, text: str) -> str:
        """Show it while there are people. Returns what the administrator should know."""
        if not people:
            NOTICE.unlink(missing_ok=True)  # the windows close by themselves, and are kept here until then
            self.notified.clear()
            self.told.clear()
            return ''
        PUBLIC.mkdir(exist_ok=True)
        write(NOTICE, json.dumps({'people': people, 'text': text}))
        if LINUX:
            self._tell_terminals(people, text)
        try:
            found = desktops()
        except (OpError, OSError, ValueError) as error:
            return f'The notice cannot be shown: {error}'
        problem = ''
        started = []
        for desktop in found:
            if desktop['id'] in self.notified:
                if not set(people) <= self.notified[desktop['id']] and notify(desktop, people, text):
                    self.notified[desktop['id']] = set(people)
                continue
            window = self.windows.get(desktop['id'])
            if window is not None and is_running(window):
                continue
            try:
                self.windows[desktop['id']] = start(desktop, command('notice'))  # also again, if the user closed it
                started.append(desktop)
            except (OpError, OSError) as error:
                log.warning('No notice for %s: %s', desktop, error)
                problem = f'The notice cannot be shown: {error}'
        if started:
            time.sleep(1.5)  # a window that cannot open is gone by now
            for desktop in started:
                if not is_running(self.windows[desktop['id']]):
                    del self.windows[desktop['id']]
                    if LINUX and notify(desktop, people, text):
                        self.notified[desktop['id']] = set(people)
                    else:
                        problem = 'The notice cannot be shown: its window did not open.'
        return problem or ('shown' if found else 'terminal' if self.told else 'nobody')

    def _tell_terminals(self, people: list, text: str) -> None:
        """Once on every terminal, also on those where somebody logs in later."""
        lines = terminals() - self.own
        self.told = {line: told for line, told in self.told.items() if line in lines}
        for line in lines:
            if not set(people) <= self.told.get(line, set()) and echo(line, f'{text} ({", ".join(people)})'):
                self.told[line] = set(people)


def terminals() -> set:
    """Terminals somebody is logged in on. New systems have no utmp, so systemd is asked too."""
    found = set()
    for program in (('who',), ('loginctl', 'list-sessions', '--no-legend')):
        try:
            found.update(re.findall(r'(?<!\S)(?:pts/\d+|tty\w+)(?!\S)', run(*program, timeout=5, check=False)))
        except OpError:
            pass  # not installed
    # systemd does not know the terminal of an SSH connection, but sshd has it in its title.
    for file in Path('/proc').glob('[0-9]*/cmdline'):
        try:
            title = re.match(rb'sshd(?:-session)?: \S+@(pts/\d+)', file.read_bytes())
        except OSError:
            continue  # it has ended
        if title:
            found.add(title.group(1).decode())
    return {f'/dev/{line}' for line in found}


def echo(line: str, text: str) -> bool:
    """Write to a terminal. Not with wall: it does not tell whether anybody was reached."""
    import fcntl
    text = ''.join(character if character.isprintable() else ' ' for character in text)
    try:
        # A terminal that was stopped with Ctrl+S must not stop the agent.
        descriptor = os.open(line, os.O_WRONLY | os.O_NOCTTY | os.O_NONBLOCK)
    except OSError:
        return False
    try:
        try:
            if struct.unpack('i', fcntl.ioctl(descriptor, 0x4B3B, bytes(4)))[0] == 1:  # KDGETMODE, KD_GRAPHICS
                return False  # a desktop runs there, it has its own notice
        except OSError:
            pass  # not a console
        os.write(descriptor, f'\r\n\a\r\n*** {text} ***\r\n\r\n'.encode())
        return True
    except OSError:
        return False
    finally:
        os.close(descriptor)


def notify(desktop: dict, people: list, text: str) -> bool:
    """A notification of the desktop, where the window cannot open (Wayland without X, for example)."""
    folder = desktop['variables'].get('XDG_RUNTIME_DIR') or f"/run/user/{desktop['uid']}"
    desktop = {**desktop, 'variables': {'DBUS_SESSION_BUS_ADDRESS': f'unix:path={folder}/bus', **desktop['variables']}}
    body = escape(f'{text} ({", ".join(people)})')
    name = 'org.freedesktop.Notifications'
    for program in (
        ['notify-send', '--app-name=SpheRealm', '--urgency=critical', '--', 'SpheRealm', body],
        ['gdbus', 'call', '--session', '--dest', name, '--object-path', '/org/freedesktop/Notifications', '--method', f'{name}.Notify',
         '--', '"SpheRealm"', '0', '""', '"SpheRealm"', json.dumps(body, ensure_ascii=False), '[]', "{'urgency': <byte 2>}", '0'],
    ):
        try:
            process = start(desktop, program)
        except OSError:
            continue  # not installed
        try:
            if process.wait(5) == 0:
                return True
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait()
    return False


def command(*arguments: str) -> list:
    python = Path(sys.executable)
    if WINDOWS and (python.with_name('pythonw.exe')).exists():
        python = python.with_name('pythonw.exe')
    return [str(python), '-I', '-B', str(VERSION_DIR / 'main.py'), *arguments]


def desktops() -> list:
    """Graphical sessions with somebody logged in."""
    if WINDOWS:
        return _windows_sessions()
    if MACOS:
        info = os.stat('/dev/console')
        return [{'id': info.st_uid, 'uid': info.st_uid}] if info.st_uid else []
    found = {}
    with open('/proc/net/unix', encoding='utf-8', errors='replace') as file:
        sockets = {line.split()[-1].lstrip('@') for line in file}
    # The variables of the desktop are only known by the programs that run on it.
    for process in Path('/proc').glob('[0-9]*'):
        try:
            uid = process.stat().st_uid
            if uid < 1000 or uid == 65534:
                continue
            pairs = (item.split(b'=', 1) for item in (process / 'environ').read_bytes().split(b'\0') if b'=' in item)
            values = {os.fsdecode(name): os.fsdecode(value) for name, value in pairs}
        except OSError:
            continue
        # Only desktops that are there: not the display of an ssh -X, nor one a tmux still remembers.
        display = re.fullmatch(r'(?:unix)?:(\d+)(?:\.\d+)?', values.get('DISPLAY', ''))
        if not display or f'/tmp/.X11-unix/X{display.group(1)}' not in sockets:
            values.pop('DISPLAY', None)
        wayland = values.get('WAYLAND_DISPLAY')
        if wayland and os.path.join(values.get('XDG_RUNTIME_DIR') or f'/run/user/{uid}', wayland) not in sockets:
            del values['WAYLAND_DISPLAY']
        name = values.get('DISPLAY') or values.get('WAYLAND_DISPLAY')
        if not name:
            continue
        variables = {name: values[name] for name in (
            'DISPLAY', 'XAUTHORITY', 'XDG_RUNTIME_DIR', 'HOME', 'WAYLAND_DISPLAY', 'XDG_SESSION_TYPE', 'DBUS_SESSION_BUS_ADDRESS') if values.get(name)}
        key = f'{uid}/{name}'
        if key not in found or len(variables) > len(found[key]['variables']):
            found[key] = {'id': key, 'uid': uid, 'variables': variables}
    # Some programs of a Wayland desktop do not know its X display: it is still one desktop.
    with_x = {desktop['uid'] for desktop in found.values() if 'DISPLAY' in desktop['variables']}
    return [desktop for desktop in found.values() if 'DISPLAY' in desktop['variables'] or desktop['uid'] not in with_x]


def start(desktop: dict, program: list, system: bool = False):
    """Start a program on a desktop, as its user. On Windows it can also stay the system there."""
    if WINDOWS:
        return _windows_start(desktop['id'], program, system)
    quiet = {'stdin': subprocess.DEVNULL, 'stdout': subprocess.DEVNULL, 'stderr': subprocess.DEVNULL}
    if os.geteuid() != 0:  # a test, without the service
        return subprocess.Popen(program, **quiet)
    if MACOS:
        return subprocess.Popen(['/bin/launchctl', 'asuser', str(desktop['uid']), '/usr/bin/sudo', '-u', f"#{desktop['uid']}", *program], **quiet)
    import pwd
    user = pwd.getpwuid(desktop['uid'])
    return subprocess.Popen(program, env={'PATH': '/usr/bin:/bin', **desktop['variables']}, cwd='/', start_new_session=True,
                            user=user.pw_uid, group=user.pw_gid, extra_groups=os.getgrouplist(user.pw_name, user.pw_gid), **quiet)


def is_running(window) -> bool:
    if WINDOWS:
        import ctypes
        if ctypes.windll.kernel32.WaitForSingleObject(ctypes.c_void_p(window), 0) == 258:  # WAIT_TIMEOUT
            return True
        ctypes.windll.kernel32.CloseHandle(ctypes.c_void_p(window))
        return False
    return window.poll() is None


def _windows_sessions() -> list:
    import ctypes
    from ctypes import wintypes

    class Session(ctypes.Structure):
        _fields_ = [('id', wintypes.DWORD), ('station', wintypes.LPWSTR), ('state', ctypes.c_int)]

    api = ctypes.WinDLL('wtsapi32', use_last_error=True)
    api.WTSFreeMemory.argtypes = [ctypes.c_void_p]
    sessions, count = ctypes.POINTER(Session)(), wintypes.DWORD()
    if not api.WTSEnumerateSessionsW(None, 0, 1, ctypes.byref(sessions), ctypes.byref(count)):
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        return [{'id': sessions[index].id} for index in range(count.value) if sessions[index].state == 0 and sessions[index].id != 0]
    finally:
        api.WTSFreeMemory(sessions)


def _windows_start(session: int, program: list, system: bool) -> int:
    """Start a program in the session of a user: a service has no desktop of its own."""
    import ctypes
    from ctypes import wintypes

    class Startup(ctypes.Structure):
        _fields_ = [('cb', wintypes.DWORD), ('reserved', wintypes.LPWSTR), ('desktop', wintypes.LPWSTR), ('title', wintypes.LPWSTR)] + [
            (name, wintypes.DWORD) for name in ('x', 'y', 'width', 'height', 'columns', 'rows', 'fill', 'flags')] + [
            ('show', wintypes.WORD), ('reserved2_size', wintypes.WORD), ('reserved2', ctypes.c_void_p),
            ('input', wintypes.HANDLE), ('output', wintypes.HANDLE), ('error', wintypes.HANDLE)]

    class Process(ctypes.Structure):
        _fields_ = [('process', wintypes.HANDLE), ('thread', wintypes.HANDLE), ('pid', wintypes.DWORD), ('tid', wintypes.DWORD)]

    kernel = ctypes.WinDLL('kernel32', use_last_error=True)
    kernel.CloseHandle.argtypes = [wintypes.HANDLE]
    sessions = ctypes.WinDLL('wtsapi32', use_last_error=True)
    sessions.WTSQueryUserToken.argtypes = [wintypes.ULONG, ctypes.POINTER(wintypes.HANDLE)]
    security = ctypes.WinDLL('advapi32', use_last_error=True)
    security.CreateProcessAsUserW.argtypes = [
        wintypes.HANDLE, wintypes.LPCWSTR, wintypes.LPWSTR, ctypes.c_void_p, ctypes.c_void_p, wintypes.BOOL, wintypes.DWORD,
        ctypes.c_void_p, wintypes.LPCWSTR, ctypes.POINTER(Startup), ctypes.POINTER(Process)]
    profile = ctypes.WinDLL('userenv', use_last_error=True)
    profile.CreateEnvironmentBlock.argtypes = [ctypes.POINTER(ctypes.c_void_p), wintypes.HANDLE, wintypes.BOOL]
    profile.DestroyEnvironmentBlock.argtypes = [ctypes.c_void_p]

    token, variables = wintypes.HANDLE(), ctypes.c_void_p()
    if system:
        # Only the system sees the login screen and the questions of User Account Control.
        _own_token(kernel, security, session, token)
    elif not sessions.WTSQueryUserToken(session, ctypes.byref(token)):
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        profile.CreateEnvironmentBlock(ctypes.byref(variables), token, False)
        startup = Startup(cb=ctypes.sizeof(Startup), desktop='winsta0\\default')
        process = Process()
        command = ctypes.create_unicode_buffer(subprocess.list2cmdline(program))
        flags = 0x08000000 | 0x00000400  # CREATE_NO_WINDOW, CREATE_UNICODE_ENVIRONMENT
        if not security.CreateProcessAsUserW(token, None, command, None, None, False, flags, variables, None,
                                             ctypes.byref(startup), ctypes.byref(process)):
            raise ctypes.WinError(ctypes.get_last_error())
        kernel.CloseHandle(process.thread)
        return process.process
    finally:
        if variables:
            profile.DestroyEnvironmentBlock(variables)
        kernel.CloseHandle(token)


def _own_token(kernel, security, session: int, token) -> None:
    """A copy of the token of this process that belongs to another session."""
    import ctypes
    from ctypes import wintypes

    kernel.GetCurrentProcess.restype = wintypes.HANDLE
    security.OpenProcessToken.argtypes = [wintypes.HANDLE, wintypes.DWORD, ctypes.POINTER(wintypes.HANDLE)]
    security.DuplicateTokenEx.argtypes = [wintypes.HANDLE, wintypes.DWORD, ctypes.c_void_p, ctypes.c_int, ctypes.c_int, ctypes.POINTER(wintypes.HANDLE)]
    security.SetTokenInformation.argtypes = [wintypes.HANDLE, ctypes.c_int, ctypes.c_void_p, wintypes.DWORD]
    own, number = wintypes.HANDLE(), wintypes.DWORD(session)
    if not security.OpenProcessToken(kernel.GetCurrentProcess(), 0x0002 | 0x0008, ctypes.byref(own)):  # DUPLICATE, QUERY
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        # MAXIMUM_ALLOWED, SecurityImpersonation, TokenPrimary; then TokenSessionId
        if not security.DuplicateTokenEx(own, 0x02000000, None, 2, 1, ctypes.byref(token)):
            raise ctypes.WinError(ctypes.get_last_error())
        if not security.SetTokenInformation(token, 12, ctypes.byref(number), ctypes.sizeof(number)):
            error = ctypes.WinError(ctypes.get_last_error())
            kernel.CloseHandle(token)
            raise error
    finally:
        kernel.CloseHandle(own)


# ------------------------------------------------------------------ Side of the user

def read() -> dict:
    """What to show, or None when nobody is connected any more."""
    try:
        if time.time() - NOTICE.stat().st_mtime > STALE:
            return None
        return json.loads(NOTICE.read_text(encoding='utf-8'))
    except (OSError, ValueError):
        return None


def show() -> int:
    content = read()
    if not content:
        return 0
    import tkinter

    window = tkinter.Tk()
    window.title('SpheRealm')
    window.overrideredirect(True)  # no title bar, so no close button
    window.attributes('-topmost', True)
    window.configure(background='#b45309')
    window.protocol('WM_DELETE_WINDOW', lambda: None)
    label = tkinter.Label(window, background='#b45309', foreground='white', font=('TkDefaultFont', 13, 'bold'), padx=24, pady=10)
    label.pack()
    position = {'x': None, 'grip': 0}

    def place() -> None:
        window.update_idletasks()
        width = window.winfo_reqwidth()
        x = (window.winfo_screenwidth() - width) // 2 if position['x'] is None else position['x']
        window.geometry(f'+{max(0, x)}+{28 if MACOS else 0}')

    # It can be pushed aside along the top, if it covers something.
    label.bind('<Button-1>', lambda event: position.update(grip=event.x))

    def drag(event) -> None:
        position['x'] = min(max(0, event.x_root - position['grip']), window.winfo_screenwidth() - window.winfo_width())
        place()

    label.bind('<B1-Motion>', drag)

    def refresh() -> None:
        content = read()
        if not content:
            window.destroy()
            return
        text = f"\u26a0  {content['text']}  ({', '.join(content['people'])})"
        if label['text'] != text:
            label.configure(text=text)
            place()
        window.attributes('-topmost', True)
        window.lift()
        window.after(1000, refresh)

    refresh()
    window.mainloop()
    return 0
