"""Screen, mouse and keyboard of a Wayland desktop (Linux), through its portal.

Only the desktop itself can show and control the screen there. A program asks for it on D-Bus
(org.freedesktop.portal.RemoteDesktop), the user allows it, and the picture comes from PipeWire.
Desktops that can do it give a token too, so the user is only asked at the first time.
"""
import ctypes
import functools
import json
import os
import pwd
import secrets
import time
from pathlib import Path

from .dbus import Bus, DBusError
from .gstreamer import GStreamer, Stream
from .helper import Final, thin
from .keys import MODIFIERS, SHIFT, find

PORTAL = 'org.freedesktop.portal.Desktop'
PLACE = '/org/freedesktop/portal/desktop'
REMOTE, CAST = 'org.freedesktop.portal.RemoteDesktop', 'org.freedesktop.portal.ScreenCast'
KEYBOARD, POINTER = 1, 2
MONITOR = 1
CURSOR = 2  # drawn into the picture
KEEP = 2  # the permission, until the user takes it back
PATIENCE = 120  # seconds the user has to answer
PAUSE = 0.01  # seconds between two events: GNOME mixes them up when they come at once, and Shift stays pressed
BUTTONS = {0: 0x110, 1: 0x112, 2: 0x111}  # left, middle, right: numbers of Linux
UNSUPPORTED = ('This desktop uses Wayland and does not let other programs control the screen ({}). GNOME and KDE Plasma can do it, '
               'or choose an Xorg session at the login.')


@functools.lru_cache(maxsize=None)
def desktop() -> 'Desktop':
    """The same for every thread: the user allows one session, not two."""
    return Desktop()


class Desktop:
    waiting = 'Waiting for the user of the computer to allow it. The question is on the screen there.'

    def __init__(self):
        self.gst = GStreamer()  # first: without it the user does not have to be asked
        try:
            self.keysyms = ctypes.CDLL('libxkbcommon.so.0').xkb_utf32_to_keysym
            self.keysyms.restype, self.keysyms.argtypes = ctypes.c_uint32, [ctypes.c_uint32]
        except (OSError, AttributeError):
            self.keysyms = None
        self.bus = None
        self.session = None
        self.allowed = 0  # devices
        self.streams = []  # {'node', 'size' of the desktop, 'first' and 'now': of the picture}
        self.shown = None  # (number of the stream, Stream)
        self.held = set()  # codes of the modifiers
        self.told = 0.0  # when the last event was sent

    # ------------------------------------------------------------------- Permission

    def prepare(self) -> str:
        """Ask the user. Returns what the administrator should know."""
        try:
            self.bus = Bus()
            version = self._property(REMOTE, 'version')
            cursors = self._property(CAST, 'AvailableCursorModes')
        except (DBusError, OSError) as error:
            raise Final(UNSUPPORTED.format(error)) from None
        try:
            return self._ask(version, cursors)
        except (DBusError, OSError) as error:
            raise Final(f'The desktop does not let the screen be controlled: {error}') from None

    def _property(self, interface: str, name: str):
        return self.bus.call(PORTAL, PLACE, 'org.freedesktop.DBus.Properties', 'Get', 'ss', interface, name)[0]

    def _ask(self, version: int, cursors: int) -> str:
        self.bus.listen(f"type='signal',sender='{PORTAL}',interface='org.freedesktop.portal.Request',member='Response'")
        self.bus.listen(f"type='signal',sender='{PORTAL}',interface='org.freedesktop.portal.Session',member='Closed'")
        # Without the portal there is no session either, and nobody would tell: the picture would just stand still.
        self.bus.listen(f"type='signal',sender='org.freedesktop.DBus',member='NameOwnerChanged',arg0='{PORTAL}'")
        session = self._request(REMOTE, 'CreateSession', '', session_handle_token=('s', f'spherealm{secrets.token_hex(8)}'))['session_handle']
        devices = {'types': ('u', KEYBOARD | POINTER)}
        if version >= 2:
            devices['persist_mode'] = ('u', KEEP)
            token = read_token()
            if token:
                devices['restore_token'] = ('s', token)
        self._request(REMOTE, 'SelectDevices', 'o', session, **devices)
        sources = {'types': ('u', MONITOR), 'multiple': ('b', True)}
        if cursors & CURSOR:
            sources['cursor_mode'] = ('u', CURSOR)
        self._request(CAST, 'SelectSources', 'o', session, **sources)
        answer = self._request(REMOTE, 'Start', 'os', session, '', timeout=PATIENCE)
        self.allowed = answer.get('devices', 0)
        missing = [name for device, name in ((POINTER, 'mouse'), (KEYBOARD, 'keyboard')) if not self.allowed & device]
        # Each can only be used once. Without control it is forgotten, or the user could never allow more.
        save_token('' if missing else answer.get('restore_token', ''))
        self.streams = [{'node': node, 'size': about.get('size'), 'first': None, 'now': None} for node, about in answer.get('streams', [])]
        if not self.streams:
            raise Final('The user of the computer did not share a display.')
        self.session = session  # from now on the other thread may use it
        return (f'The user of the computer only allowed looking at the screen, not the {" and the ".join(missing)}. '
                'GNOME has a switch for it in its question: "Allow Remote Interaction".') if missing else ''

    def _request(self, interface: str, method: str, signature: str, *values, timeout: float = 30, **options) -> dict:
        """The portal answers with the name of a request, and later with its result."""
        options['handle_token'] = ('s', f'spherealm{secrets.token_hex(8)}')
        request, = self.bus.call(PORTAL, PLACE, interface, method, signature + 'a{sv}', *values, options)
        answer = self.bus.signal(lambda signal: signal['path'] == request and signal['member'] == 'Response', timeout)
        if answer is None:
            raise Final('The user of the computer did not answer.' if method == 'Start' else f'The desktop did not answer ({method}).')
        code, results = answer['body']
        if code:
            raise Final('The user of the computer did not allow it.' if method == 'Start' and code == 1
                        else f'The desktop does not let the screen be controlled ({method}).')
        return results

    # ------------------------------------------------------------------- Picture

    def displays(self) -> list:
        """Next to each other, wherever they are: so a place tells which stream it belongs to."""
        found, x = [], 0
        for stream in self.streams:
            width, height = stream['size'] or stream['now'] or (1, 1)
            if stream['size'] and stream['now'] != stream['first']:  # the resolution was changed
                width, height = (max(1, round(size * now / first)) for size, now, first in zip(stream['size'], stream['now'], stream['first']))
            found.append({'x': x, 'y': 0, 'width': width, 'height': height})
            x += width
        return found

    def capture(self, display: dict, widest):
        # The user can stop it at any time, and must not be overruled with the token.
        try:
            closed = self.bus.signal(lambda signal: signal['member'] == 'NameOwnerChanged' or (
                signal['member'] == 'Closed' and signal['path'] == self.session))
        except OSError as error:
            raise Final(str(error)) from None
        if closed:
            raise Final('The desktop has ended the sharing of the screen: the user has stopped it, or the screen was locked.')
        number = self._number(display['x'])
        stream = self.streams[number]
        if self.shown is None or self.shown[0] != number:
            if self.shown:
                self.shown[1].close()
                self.shown = None
            self.shown = number, self._open(stream['node'])
        problem = self.shown[1].problem()
        if problem:
            raise Final(f'The desktop does not send the picture of the screen any more: {problem}')
        picture = self.shown[1].read()
        if picture is None:
            return None
        width, height, data = picture
        stream['now'] = (width, height)
        stream['first'] = stream['first'] or stream['now']
        step = -(-width // (widest * 2)) if widest else 1
        return thin(width, height, data, step) if step > 1 else picture

    def _number(self, x: int) -> int:
        return max(number for number, display in enumerate(self.displays()) if number == 0 or display['x'] <= x)

    def _open(self, node: int) -> Stream:
        try:
            file, = self.bus.call(PORTAL, PLACE, CAST, 'OpenPipeWireRemote', 'oa{sv}', self.session, {})
        except (DBusError, OSError) as error:
            raise Final(f'The picture of the screen cannot be read: {error}') from None
        try:
            return Stream(self.gst, f'pipewiresrc fd={file} path={node}')
        except Exception:
            os.close(file)
            raise

    # ------------------------------------------------------------------- Control

    def _tell(self, device: int, method: str, signature: str, *values) -> None:
        if self.session and self.allowed & device:
            if method != 'NotifyPointerMotionAbsolute':  # the mouse itself does not have to wait
                time.sleep(max(0.0, self.told + PAUSE - time.monotonic()))
            self.told = time.monotonic()
            self.bus.tell(PORTAL, PLACE, REMOTE, method, 'oa{sv}' + signature, self.session, {}, *values)

    def move(self, x: int, y: int, buttons) -> None:
        number = self._number(x)
        self._tell(POINTER, 'NotifyPointerMotionAbsolute', 'udd', self.streams[number]['node'], float(x - self.displays()[number]['x']), float(y))

    def button(self, button: int, down: bool, x: int, y: int) -> None:
        self._tell(POINTER, 'NotifyPointerButton', 'iu', BUTTONS[button], int(down))

    def wheel(self, dx: int, dy: int) -> None:
        for axis, steps in enumerate((dy, dx)):
            if steps:
                self._tell(POINTER, 'NotifyPointerAxisDiscrete', 'ui', axis, steps)

    def _press(self, keysym: int, down: bool) -> None:
        self._tell(KEYBOARD, 'NotifyKeyboardKeysym', 'iu', keysym, int(down))

    def key(self, code: str, key: str, down: bool) -> None:
        keysym = find(code, key, 2)
        if keysym:
            if code in MODIFIERS:
                (self.held.add if down else self.held.discard)(code)
            self._press(keysym, down)

    def type(self, text: str) -> None:
        held = [find(code, '', 2) for code in self.held if code in SHIFT]
        for keysym in held:
            self._press(keysym, False)
        for character in text:
            keysym = self._keysym(character)
            if keysym:
                self._press(keysym, True)
                self._press(keysym, False)
        for keysym in held:
            self._press(keysym, True)

    def _keysym(self, character: str) -> int:
        if character in '\n\t':
            return {'\n': 0xFF0D, '\t': 0xFF09}[character]
        number = ord(character)
        if self.keysyms:  # knows the old names too, which keyboard layouts use: ő is 0x1F5
            return self.keysyms(number)
        return number if 0x20 <= number <= 0x7E or 0xA0 <= number <= 0xFF else 0x01000000 + number

    def finish(self) -> None:
        self.held.clear()


# ------------------------------------------------------------------- Token

def token_file() -> Path:
    """It belongs to the user, as the permission does."""
    home = os.environ.get('HOME') or pwd.getpwuid(os.getuid()).pw_dir
    return Path(home, '.local', 'state', 'spherealm-agent', 'screen.json')


def read_token() -> str:
    try:
        return str(json.loads(token_file().read_text(encoding='utf-8'))['token'])
    except (OSError, ValueError, KeyError, TypeError):
        return ''


def save_token(token: str) -> None:
    from ..paths import write
    file = token_file()
    try:
        if not token:
            file.unlink(missing_ok=True)
            return
        file.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        write(file, json.dumps({'token': token}), 0o600)
    except OSError:
        pass  # the user is asked again next time
