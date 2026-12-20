"""Screen, mouse and keyboard of macOS, through CoreGraphics."""
import ctypes
import os
import subprocess
import sys
import time
from ctypes import POINTER, byref, c_bool, c_double, c_int32, c_int64, c_size_t, c_uint16, c_uint32, c_uint64, c_void_p

from .keys import ALT, CONTROL, META, SHIFT, find


class Point(ctypes.Structure):
    _fields_ = [('x', c_double), ('y', c_double)]


class Rect(ctypes.Structure):
    _fields_ = [('x', c_double), ('y', c_double), ('width', c_double), ('height', c_double)]


FLAGS = {**dict.fromkeys(SHIFT, 0x20000), **dict.fromkeys(CONTROL, 0x40000), **dict.fromkeys(ALT, 0x80000), **dict.fromkeys(META, 0x100000)}
# Event for button down, up and drag
BUTTONS = {0: (1, 2, 6, 0), 2: (3, 4, 7, 1), 1: (25, 26, 27, 2)}
ARROWS = ('Arrow', 'Home', 'End', 'Page', 'Delete', 'Insert')


def library():
    graphics = ctypes.CDLL('/System/Library/Frameworks/CoreGraphics.framework/CoreGraphics')
    for name, result, *arguments in (
        ('CGPreflightScreenCaptureAccess', c_bool), ('CGRequestScreenCaptureAccess', c_bool),
        ('CGPreflightPostEventAccess', c_bool), ('CGRequestPostEventAccess', c_bool),
        ('CGGetActiveDisplayList', c_int32, c_uint32, POINTER(c_uint32), POINTER(c_uint32)),
        ('CGDisplayBounds', Rect, c_uint32), ('CGDisplayCreateImage', c_void_p, c_uint32),
        ('CGImageGetWidth', c_size_t, c_void_p), ('CGImageGetHeight', c_size_t, c_void_p), ('CGImageRelease', None, c_void_p),
        ('CGColorSpaceCreateDeviceRGB', c_void_p),
        ('CGBitmapContextCreate', c_void_p, c_void_p, c_size_t, c_size_t, c_size_t, c_size_t, c_void_p, c_uint32),
        ('CGContextDrawImage', None, c_void_p, Rect, c_void_p), ('CGContextRelease', None, c_void_p),
        ('CGEventCreateMouseEvent', c_void_p, c_void_p, c_uint32, Point, c_uint32),
        ('CGEventCreateKeyboardEvent', c_void_p, c_void_p, c_uint16, c_bool),
        ('CGEventCreateScrollWheelEvent2', c_void_p, c_void_p, c_uint32, c_uint32, c_int32, c_int32, c_int32),
        ('CGEventKeyboardSetUnicodeString', None, c_void_p, c_size_t, POINTER(c_uint16)),
        ('CGEventSetIntegerValueField', None, c_void_p, c_uint32, c_int64), ('CGEventSetFlags', None, c_void_p, c_uint64),
        ('CGEventPost', None, c_uint32, c_void_p), ('CFRelease', None, c_void_p),
    ):
        function = getattr(graphics, name)
        function.restype, function.argtypes = result, arguments
    return graphics


class Desktop:
    def __init__(self):
        self.graphics = library()
        self.colors = self.graphics.CGColorSpaceCreateDeviceRGB()
        self.held = set()  # modifiers
        self.click = (0, 0, 0, -1)  # time, x, y, button of the last one
        self.clicks = 1
        self.buffer = self.buffer_size = None

    def prepare(self) -> str:
        """Ask for the permissions. The user of the Mac has to give them, nothing else can."""
        from .helper import Problem
        program = os.path.realpath(sys.executable)
        if not self.graphics.CGPreflightScreenCaptureAccess() and not self.graphics.CGRequestScreenCaptureAccess():
            raise Problem(f'macOS does not let the agent see the screen yet. On the Mac open System Settings, Privacy & Security, and turn on '
                          f'{os.path.basename(program)} in Screen Recording and in Accessibility, then connect again. If it is not in the list, add it: {program}')
        # Turns the display on
        subprocess.Popen(['/usr/bin/caffeinate', '-u', '-t', '5'], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        if not self.graphics.CGPreflightPostEventAccess() and not self.graphics.CGRequestPostEventAccess():
            return (f'You can only watch: macOS does not let the agent use the mouse and the keyboard yet. On the Mac turn on '
                    f'{os.path.basename(program)} in System Settings, Privacy & Security, Accessibility, then connect again. ({program})')
        return ''

    def displays(self) -> list:
        numbers, count = (c_uint32 * 16)(), c_uint32()
        self.graphics.CGGetActiveDisplayList(16, numbers, byref(count))
        found = []
        for number in numbers[:count.value]:
            bounds = self.graphics.CGDisplayBounds(number)
            found.append({'id': number, 'x': int(bounds.x), 'y': int(bounds.y), 'width': int(bounds.width), 'height': int(bounds.height)})
        return found

    def capture(self, display: dict, widest):
        image = self.graphics.CGDisplayCreateImage(display['id'])
        if not image:
            return None
        try:
            return self.pixels(image, widest)
        finally:
            self.graphics.CGImageRelease(image)

    def pixels(self, image, widest):
        from .helper import fit
        width, height = fit(self.graphics.CGImageGetWidth(image), self.graphics.CGImageGetHeight(image), widest)
        if self.buffer_size != (width, height):
            self.buffer, self.buffer_size = ctypes.create_string_buffer(width * height * 4), (width, height)
        # 8198: blue, green, red and an unused byte in the memory
        context = self.graphics.CGBitmapContextCreate(self.buffer, width, height, 8, width * 4, self.colors, 8198)
        if not context:
            return None
        self.graphics.CGContextDrawImage(context, Rect(0, 0, width, height), image)
        self.graphics.CGContextRelease(context)
        return width, height, self.buffer.raw

    def _post(self, event, flags=None) -> None:
        if event:
            if flags is not None:
                self.graphics.CGEventSetFlags(event, flags)
            self.graphics.CGEventPost(0, event)
            self.graphics.CFRelease(event)

    def _flags(self) -> int:
        flags = 0
        for code in self.held:
            flags |= FLAGS[code]
        return flags

    def move(self, x: int, y: int, buttons) -> None:
        button = next(iter(buttons), None)
        kind, number = (5, 0) if button is None else (BUTTONS[button][2], BUTTONS[button][3])
        self._post(self.graphics.CGEventCreateMouseEvent(None, kind, Point(x, y), number), self._flags())

    def button(self, button: int, down: bool, x: int, y: int) -> None:
        if down:
            at, last_x, last_y, last = self.click
            near = abs(x - last_x) < 5 and abs(y - last_y) < 5
            self.clicks = self.clicks + 1 if last == button and near and time.monotonic() - at < 0.5 else 1
            self.click = (time.monotonic(), x, y, button)
        press, release, _, number = BUTTONS[button]
        event = self.graphics.CGEventCreateMouseEvent(None, press if down else release, Point(x, y), number)
        if event:
            self.graphics.CGEventSetIntegerValueField(event, 1, self.clicks)  # or a double click is two clicks
        self._post(event, self._flags())

    def wheel(self, dx: int, dy: int) -> None:
        self._post(self.graphics.CGEventCreateScrollWheelEvent2(None, 1, 2, -dy, -dx, 0), self._flags())  # in lines

    def key(self, code: str, key: str, down: bool) -> None:
        number = find(code, key, 1)
        if number is None:
            return
        if code in FLAGS:
            (self.held.add if down else self.held.discard)(code)
        event = self.graphics.CGEventCreateKeyboardEvent(None, number, down)
        if event and len(key) == 1 and key.isascii():
            # On a Mac with another layout the key alone would be another letter.
            self.graphics.CGEventKeyboardSetUnicodeString(event, 1, (c_uint16 * 1)(ord(key.lower())))
        flags = self._flags()
        if code.startswith(ARROWS):
            flags |= 0x800000  # as on a real keyboard (Fn)
        self._post(event, flags)

    def type(self, text: str) -> None:
        for character in text:
            if character in '\n\t':
                for down in (True, False):
                    self._post(self.graphics.CGEventCreateKeyboardEvent(None, 36 if character == '\n' else 48, down), 0)
                continue
            data = character.encode('utf-16-le')
            units = (c_uint16 * (len(data) // 2)).from_buffer_copy(data)
            for down in (True, False):
                event = self.graphics.CGEventCreateKeyboardEvent(None, 0, down)
                if event:
                    self.graphics.CGEventKeyboardSetUnicodeString(event, len(units), units)
                self._post(event, 0)
            if len(text) > 1:
                time.sleep(0.003)  # programs lose characters that come at once

    def finish(self) -> None:
        self.held.clear()
