"""Screen, mouse and keyboard of an X server (Linux), through libX11 and the XTEST extension."""
import ctypes
import time
from ctypes import POINTER, byref, c_char_p, c_int, c_uint, c_ulong, c_void_p

from .keys import MODIFIERS, find


class Image(ctypes.Structure):
    _fields_ = [(name, c_int) for name in ('width', 'height', 'xoffset', 'format')] + [('data', c_void_p)] + [
        (name, c_int) for name in ('byte_order', 'bitmap_unit', 'bitmap_bit_order', 'bitmap_pad', 'depth', 'bytes_per_line', 'bits_per_pixel')]


class Monitor(ctypes.Structure):
    _fields_ = [('name', c_ulong)] + [
        (name, c_int) for name in ('primary', 'automatic', 'outputs', 'x', 'y', 'width', 'height', 'mm_width', 'mm_height')] + [('list', c_void_p)]


ErrorHandler = ctypes.CFUNCTYPE(c_int, c_void_p, c_void_p)
ignore = ErrorHandler(lambda _display, _error: 0)  # the standard one ends the program, for example when the resolution changes
SHIFT = 0xFFE1


def load(name: str, functions: tuple):
    from .helper import Problem
    try:
        library = ctypes.CDLL(name)
    except OSError:
        raise Problem(f'{name} is not installed on this computer. Debian, Ubuntu: apt install libxtst6, Fedora, RHEL: dnf install libXtst') from None
    for function, result, *arguments in functions:
        getattr(library, function).restype, getattr(library, function).argtypes = result, arguments
    return library


class Desktop:
    """One for every thread: each has its own connection to the server."""

    def __init__(self):
        from .helper import Problem
        self.x = load('libX11.so.6', (
            ('XOpenDisplay', c_void_p, c_char_p), ('XDefaultRootWindow', c_ulong, c_void_p), ('XDefaultScreen', c_int, c_void_p),
            ('XDisplayWidth', c_int, c_void_p, c_int), ('XDisplayHeight', c_int, c_void_p, c_int), ('XSetErrorHandler', c_void_p, ErrorHandler),
            ('XGetImage', POINTER(Image), c_void_p, c_ulong, c_int, c_int, c_uint, c_uint, c_ulong, c_int), ('XFree', c_int, c_void_p),
            ('XGetGeometry', c_int, c_void_p, c_ulong, POINTER(c_ulong), POINTER(c_int), POINTER(c_int), POINTER(c_uint), POINTER(c_uint), POINTER(c_uint), POINTER(c_uint)),
            ('XKeysymToKeycode', ctypes.c_ubyte, c_void_p, c_ulong), ('XkbKeycodeToKeysym', c_ulong, c_void_p, ctypes.c_ubyte, c_int, c_int),
            ('XDisplayKeycodes', c_int, c_void_p, POINTER(c_int), POINTER(c_int)),
            ('XGetKeyboardMapping', POINTER(c_ulong), c_void_p, ctypes.c_ubyte, c_int, POINTER(c_int)),
            ('XChangeKeyboardMapping', c_int, c_void_p, c_int, c_int, POINTER(c_ulong), c_int), ('XSync', c_int, c_void_p, c_int), ('XFlush', c_int, c_void_p),
        ))
        self.test = load('libXtst.so.6', (
            ('XTestFakeMotionEvent', c_int, c_void_p, c_int, c_int, c_int, c_ulong), ('XTestFakeButtonEvent', c_int, c_void_p, c_uint, c_int, c_ulong),
            ('XTestFakeKeyEvent', c_int, c_void_p, c_uint, c_int, c_ulong),
        ))
        try:
            self.monitors = load('libXrandr.so.2', (
                ('XRRGetMonitors', POINTER(Monitor), c_void_p, c_ulong, c_int, POINTER(c_int)), ('XRRFreeMonitors', None, POINTER(Monitor))))
        except (Problem, AttributeError):
            self.monitors = None  # then all of them are one picture
        self.x.XSetErrorHandler(ignore)
        self.display = self.x.XOpenDisplay(None)
        if not self.display:
            raise Problem('The desktop of the user cannot be opened.')
        self.root = self.x.XDefaultRootWindow(self.display)
        self.held = set()  # codes of the modifiers
        self.spare = None  # (key without a meaning, what it types now)

    def prepare(self) -> str:
        return ''

    def displays(self) -> list:
        found = []
        if self.monitors:
            count = c_int()
            monitors = self.monitors.XRRGetMonitors(self.display, self.root, 1, byref(count))
            if monitors:
                found = [{key: getattr(monitors[index], key) for key in ('x', 'y', 'width', 'height')} for index in range(count.value)]
                self.monitors.XRRFreeMonitors(monitors)
        if not found:
            root, x, y, width, height, border, depth = c_ulong(), c_int(), c_int(), c_uint(), c_uint(), c_uint(), c_uint()
            self.x.XGetGeometry(self.display, self.root, *map(byref, (root, x, y, width, height, border, depth)))
            found = [{'x': 0, 'y': 0, 'width': width.value, 'height': height.value}]
        return found

    def capture(self, display: dict, widest):
        from .helper import Problem
        width, height = display['width'], display['height']
        image = self.x.XGetImage(self.display, self.root, display['x'], display['y'], width, height, 0xFFFFFFFF, 2)  # ZPixmap
        if not image:
            return None
        try:
            content = image.contents
            if content.bits_per_pixel != 32 or content.byte_order != 0:
                raise Problem(f'This display has {content.bits_per_pixel} bits for a pixel, only 32 is supported.')
            data = ctypes.string_at(content.data, content.bytes_per_line * height)
            if content.bytes_per_line != width * 4:
                data = b''.join(data[row * content.bytes_per_line:row * content.bytes_per_line + width * 4] for row in range(height))
        finally:
            self.x.XFree(image.contents.data)
            self.x.XFree(image)
        # Not made smaller, except by leaving out pixels of very large displays
        step = -(-width // (widest * 2)) if widest else 1
        if step > 1:
            return self._thin(width, height, data, step)
        return width, height, data

    @staticmethod
    def _thin(width: int, height: int, data: bytes, step: int) -> tuple:
        pixels = memoryview(data).cast('I')
        rows = [pixels[row * width:(row + 1) * width].tolist()[::step] for row in range(0, height, step)]
        import array
        return len(rows[0]), len(rows), array.array('I', [pixel for row in rows for pixel in row]).tobytes()

    def move(self, x: int, y: int, buttons) -> None:
        self.test.XTestFakeMotionEvent(self.display, -1, x, y, 0)
        self.x.XFlush(self.display)

    def button(self, button: int, down: bool, x: int, y: int) -> None:
        self.test.XTestFakeButtonEvent(self.display, button + 1, down, 0)
        self.x.XFlush(self.display)

    def wheel(self, dx: int, dy: int) -> None:
        for steps, back, forward in ((dy, 4, 5), (dx, 6, 7)):
            for _ in range(abs(steps)):
                for down in (True, False):
                    self.test.XTestFakeButtonEvent(self.display, forward if steps > 0 else back, down, 0)
        self.x.XFlush(self.display)

    def _press(self, keycode: int, down: bool) -> None:
        self.test.XTestFakeKeyEvent(self.display, keycode, down, 0)

    def key(self, code: str, key: str, down: bool) -> None:
        keysym = find(code, key, 2)
        keycode = keysym and self.x.XKeysymToKeycode(self.display, keysym)
        if keycode:
            if code in MODIFIERS:
                (self.held.add if down else self.held.discard)(code)
            self._press(keycode, down)
            self.x.XFlush(self.display)

    def type(self, text: str) -> None:
        shift = self.x.XKeysymToKeycode(self.display, SHIFT)
        held = [self.x.XKeysymToKeycode(self.display, find(code, '', 2)) for code in self.held if code.startswith('Shift')]
        for keycode in held:
            self._press(keycode, False)
        for character in text:
            number = ord(character)
            keysym = {'\n': 0xFF0D, '\t': 0xFF09}.get(character) or (number if 0x20 <= number <= 0x7E or 0xA0 <= number <= 0xFF else 0x01000000 + number)
            keycode, shifted = self._find(keysym)
            if shifted:
                self._press(shift, True)
            for down in (True, False):
                self._press(keycode, down)
            if shifted:
                self._press(shift, False)
            self.x.XFlush(self.display)
            if len(text) > 1:
                time.sleep(0.003)
        for keycode in held:
            self._press(keycode, True)
        self.x.XFlush(self.display)

    def _find(self, keysym: int) -> tuple:
        """A key that types it, and whether with Shift. If there is none, a free key learns it."""
        keycode = self.x.XKeysymToKeycode(self.display, keysym)
        if keycode:
            for level in (0, 1):
                if self.x.XkbKeycodeToKeysym(self.display, keycode, 0, level) == keysym:
                    return keycode, level == 1
        if self.spare is None:
            self.spare = (self._free(), None)
        if self.spare[1] != keysym:
            self._teach(self.spare[0], keysym)
            self.spare = (self.spare[0], keysym)
            time.sleep(0.03)  # the programs have to hear about it
        return self.spare[0], False

    def _free(self) -> int:
        first, last, width = c_int(), c_int(), c_int()
        self.x.XDisplayKeycodes(self.display, byref(first), byref(last))
        count = last.value - first.value + 1
        names = self.x.XGetKeyboardMapping(self.display, first.value, count, byref(width))
        try:
            for index in reversed(range(count)):
                if not any(names[index * width.value + column] for column in range(width.value)):
                    return first.value + index
        finally:
            self.x.XFree(names)
        return last.value

    def _teach(self, keycode: int, keysym: int) -> None:
        self.x.XChangeKeyboardMapping(self.display, keycode, 2, (c_ulong * 2)(keysym, keysym), 1)
        self.x.XSync(self.display, False)

    def finish(self) -> None:
        self.held.clear()
        if self.spare and self.spare[1]:
            self._teach(self.spare[0], 0)
            self.spare = None
        self.x.XSync(self.display, False)
