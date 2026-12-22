"""Runs on the desktop of the user: sends what changed on the screen, and moves the mouse and the keys.

A message to the agent starts with its kind:
  0  JSON: the screens, the size of the picture, what it waits for, or an error
  1  a part of the picture: last part of this picture? (1 byte), x, y, width, height (2 bytes each),
     then the pixels as blue, green, red and an unused byte, compressed with zlib
"""
import array
import json
import os
import socket
import struct
import sys
import threading
import time
import zlib
from pathlib import Path

from .keys import ALT, CONTROL, META

BAND = 32  # rows that are compared at once
TILE = 64  # columns
PART = 2 * 1024 * 1024  # bytes of pixels in a message, so it cannot be too long even if nothing is gained by compressing
QUALITIES = {  # widest picture, bits of a color that are kept
    'fast': (1280, 0xF0), 'balanced': (1920, 0xF8), 'sharp': (None, 0xFF),
}
WAITING = 2  # pictures that may be on the way
BUSY, IDLE = 1 / 15, 1 / 4  # seconds between two pictures


class Problem(Exception):
    """What the administrator has to know."""


class Final(Problem):
    """Not to be tried again by itself: the user of the computer has decided so."""


def desktop():
    if sys.platform == 'win32':
        from .windows import Desktop
    elif sys.platform == 'darwin':
        from .macos import Desktop
    elif os.environ.get('WAYLAND_DISPLAY') or os.environ.get('XDG_SESSION_TYPE') == 'wayland':
        from .wayland import desktop as Desktop
    else:
        from .x11 import Desktop
    return Desktop()


def fit(width: int, height: int, widest) -> tuple:
    if not widest or width <= widest:
        return width, height
    return widest, max(1, round(height * widest / width))


def thin(width: int, height: int, data: bytes, step: int) -> tuple:
    """Made smaller by leaving out pixels."""
    pixels = memoryview(data).cast('I')
    rows = [pixels[row * width:(row + 1) * width].tolist()[::step] for row in range(0, height, step)]
    return len(rows[0]), len(rows), array.array('I', [pixel for row in rows for pixel in row]).tobytes()


class Encoder:
    """Finds the parts that changed since the last picture."""

    def __init__(self):
        self.last = None
        self.size = None

    def encode(self, width: int, height: int, pixels: bytes, keep: int = 0xFF) -> list:
        """[(x, y, width, height, compressed pixels)]"""
        if keep != 0xFF:
            pixels = pixels.translate(bytes(value & keep for value in range(256)))
        last = self.last if self.size == (width, height) else None
        self.last, self.size = pixels, (width, height)
        if pixels == last:
            return []
        row = width * 4
        areas = []  # [left, right, top, bottom]
        for top in range(0, height, BAND):
            bottom = min(top + BAND, height)
            left, right = 0, width
            if last:
                new, old = pixels[top * row:bottom * row], last[top * row:bottom * row]
                if new == old:
                    continue
                left, right = self._columns(new, old, row, width)
            area = areas[-1] if areas else None
            if area and area[:2] == [left, right] and area[3] == top and (bottom - area[2]) * (right - left) * 4 <= PART:
                area[3] = bottom
            else:
                areas.append([left, right, top, bottom])
        parts = []
        for left, right, top, bottom in areas:
            if right - left == width:
                data = pixels[top * row:bottom * row]
            else:
                data = b''.join(pixels[y * row + left * 4:y * row + right * 4] for y in range(top, bottom))
            parts.append((left, top, right - left, bottom - top, zlib.compress(data, 1)))
        return parts

    @staticmethod
    def _columns(new: bytes, old: bytes, row: int, width: int) -> tuple:
        """First and last column that differ, in steps of a tile."""
        def differs(left: int) -> bool:
            right = min(left + TILE, width) * 4
            return any(new[start + left * 4:start + right] != old[start + left * 4:start + right] for start in range(0, len(new), row))

        columns = range(0, width, TILE)
        left = next(column for column in columns if differs(column))
        right = next(column for column in reversed(columns) if differs(column))
        return left, min(right + TILE, width)


class Helper:
    def __init__(self, connection, view: dict):
        self.connection = connection
        self.view = view
        self.waiting = 0  # pictures without an answer
        self.counting = threading.Lock()
        self.active = time.monotonic()
        self.wake = threading.Event()
        self.sending = threading.Lock()
        self.area = None  # of the display that is shown: x, y, width, height

    def send(self, data: bytes) -> None:
        with self.sending:
            self.connection.sendall(struct.pack('>I', len(data)) + data)

    def tell(self, **message) -> None:
        self.send(b'\0' + json.dumps(message).encode())

    # ------------------------------------------------------------------- Picture

    def show(self) -> None:
        screen = desktop()
        encoder = Encoder()
        told = None
        failures = 0
        if getattr(screen, 'waiting', ''):
            self.tell(waiting=screen.waiting)
        warning = screen.prepare()
        while True:
            started = time.monotonic()
            if self.waiting >= WAITING:
                self.wake.wait(0.5)
                self.wake.clear()
                continue
            widest, keep = QUALITIES.get(self.view.get('quality'), QUALITIES['balanced'])
            displays = screen.displays()
            number = self.view.get('display') or 0
            number = number if 0 <= number < len(displays) else 0
            picture = screen.capture(displays[number], widest) if displays else None
            if picture is None:  # for a moment, while the resolution changes or a screen is locked
                failures += 1
                if failures > 20:
                    raise Problem('The picture of the screen cannot be read. The display may be off.')
                time.sleep(0.25)
                continue
            failures = 0
            width, height, pixels = picture
            self.area = tuple(displays[number][key] for key in ('x', 'y', 'width', 'height'))
            about = {'system': sys.platform, 'displays': [f"{index + 1}: {display['width']} × {display['height']}" for index, display in enumerate(displays)],
                     'display': number, 'width': width, 'height': height, 'warning': warning}
            if about != told:
                self.tell(**about)
                told, encoder.last = about, None
            parts = encoder.encode(width, height, pixels, keep)
            if parts:
                with self.counting:
                    self.waiting += 1
                self.active = time.monotonic()
                for index, (x, y, part_width, part_height, data) in enumerate(parts):
                    self.send(struct.pack('>BBHHHH', 1, index == len(parts) - 1, x, y, part_width, part_height) + data)
            pause = BUSY if time.monotonic() - self.active < 2 else IDLE
            self.wake.wait(max(0.005, pause - (time.monotonic() - started)))
            self.wake.clear()

    # ------------------------------------------------------------------- Control

    def control(self) -> None:
        """In a thread of its own, so the mouse does not wait for the picture."""
        pressed = Pressed(desktop())
        try:
            stream = self.connection.makefile('rb')
            while head := stream.read(4):
                for event in json.loads(stream.read(struct.unpack('>I', head)[0])):
                    try:
                        self.event(pressed, event)
                    except (KeyError, TypeError, ValueError, AttributeError):
                        pass  # a wrong message is no reason to leave keys pressed
        except (OSError, ValueError, struct.error):
            pass
        finally:
            try:
                pressed.release()
            finally:
                os._exit(0)  # the administrator is gone

    def event(self, pressed: 'Pressed', event: dict) -> None:
        kind = event['t']
        if kind == 'ack':
            with self.counting:
                self.waiting = max(0, self.waiting - 1)
            self.wake.set()
            return
        if kind == 'view':
            self.view = {'display': event.get('display'), 'quality': event.get('quality')}
            self.wake.set()
            return
        if time.monotonic() - self.active > 2:
            self.wake.set()
        self.active = time.monotonic()
        pressed.handle(event, self.area)


class Pressed:
    """Passes the events on, and knows what is still held down."""

    def __init__(self, screen):
        self.screen = screen
        self.keys = {}  # code => key, as it was pressed
        self.buttons = set()
        self.place = None

    def handle(self, event: dict, area) -> None:
        kind = event['t']
        if kind in ('move', 'button', 'wheel'):
            if not area:
                return
            x, y, width, height = area
            place = [min(max(float(event[name]), 0.0), 1.0) for name in ('x', 'y')]
            place = (x + min(int(place[0] * width), width - 1), y + min(int(place[1] * height), height - 1))
            if place != self.place:  # or letting go of the button would look like dragging
                self.place = place
                self.screen.move(*place, self.buttons)
            if kind == 'button' and event['b'] in (0, 1, 2):
                (self.buttons.add if event['down'] else self.buttons.discard)(event['b'])
                self.screen.button(event['b'], bool(event['down']), *self.place)
            elif kind == 'wheel':
                steps = [max(-20, min(20, int(event.get(name, 0)))) for name in ('dx', 'dy')]
                self.screen.wheel(*steps)
        elif kind == 'key':
            self.key(str(event['code']), str(event['key']), bool(event['down']))
        elif kind == 'type':
            # The local keyboard may need Alt Gr for this character, the program here would see a shortcut.
            for code in [code for code in self.keys if code in CONTROL + ALT + META]:
                self.key(code, self.keys[code], False)
            self.screen.type(str(event['text'])[:100_000].replace('\r\n', '\n').replace('\r', '\n'))
        elif kind == 'release':
            self.release()

    def key(self, code: str, key: str, down: bool) -> None:
        if down:
            self.keys.setdefault(code, key)
        elif code not in self.keys:
            return
        # With Shift let go first, the key has another name at the end than at the beginning.
        self.screen.key(code, self.keys[code], down)
        if not down:
            del self.keys[code]

    def release(self) -> None:
        for code in list(self.keys):
            self.key(code, '', False)
        for button in list(self.buttons):
            self.screen.button(button, False, *self.place)
        self.buttons.clear()
        self.screen.finish()


def run(path: str) -> int:
    order = json.loads(Path(path).read_text(encoding='utf-8'))
    connection = socket.create_connection(('127.0.0.1', order['port']), 10)
    connection.settimeout(None)
    connection.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
    helper = Helper(connection, order['view'])
    helper.send(order['token'].encode())
    try:
        desktop()  # tells what is missing before the other thread needs it too
        control = threading.Thread(target=helper.control, daemon=True)
        control.start()
        try:
            helper.show()
        except Exception as error:
            helper.tell(error=describe(error), final=isinstance(error, Final))
            connection.shutdown(socket.SHUT_RDWR)
            control.join(5)  # lets go of the keys, and ends the program
    except ConnectionError:
        pass
    except Exception as error:
        helper.tell(error=describe(error))
    return 0


def describe(error: Exception) -> str:
    return str(error) if isinstance(error, Problem) else f'{type(error).__name__}: {error}'
