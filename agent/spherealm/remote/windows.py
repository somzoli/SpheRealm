"""Screen, mouse and keyboard of Windows, through GDI and SendInput.

Runs as the system in the session of the user, so it also sees the login screen and the questions of
User Account Control. Those are on another desktop, which every thread has to change to.
"""
import ctypes
from ctypes import POINTER, byref, sizeof
from ctypes import wintypes as w

from .keys import KEYS, find

user = ctypes.WinDLL('user32', use_last_error=True)
gdi = ctypes.WinDLL('gdi32', use_last_error=True)
kernel = ctypes.WinDLL('kernel32', use_last_error=True)
POINTER_SIZED = ctypes.c_size_t


class MouseInput(ctypes.Structure):
    _fields_ = [('dx', w.LONG), ('dy', w.LONG), ('data', w.DWORD), ('flags', w.DWORD), ('time', w.DWORD), ('extra', POINTER_SIZED)]


class KeyInput(ctypes.Structure):
    _fields_ = [('key', w.WORD), ('scan', w.WORD), ('flags', w.DWORD), ('time', w.DWORD), ('extra', POINTER_SIZED)]


class AnyInput(ctypes.Union):
    _fields_ = [('mouse', MouseInput), ('key', KeyInput)]


class Input(ctypes.Structure):
    _fields_ = [('kind', w.DWORD), ('data', AnyInput)]


class BitmapInfo(ctypes.Structure):
    _fields_ = [('size', w.DWORD), ('width', w.LONG), ('height', w.LONG), ('planes', w.WORD), ('bits', w.WORD), ('compression', w.DWORD),
                ('image', w.DWORD), ('x', w.LONG), ('y', w.LONG), ('used', w.DWORD), ('important', w.DWORD), ('colors', w.DWORD * 3)]


MonitorFound = ctypes.WINFUNCTYPE(w.BOOL, w.HANDLE, w.HDC, POINTER(w.RECT), w.LPARAM)
for function, result, *arguments in (
    (user.OpenInputDesktop, w.HANDLE, w.DWORD, w.BOOL, w.DWORD), (user.SetThreadDesktop, w.BOOL, w.HANDLE), (user.CloseDesktop, w.BOOL, w.HANDLE),
    (user.EnumDisplayMonitors, w.BOOL, w.HDC, ctypes.c_void_p, MonitorFound, w.LPARAM), (user.GetSystemMetrics, ctypes.c_int, ctypes.c_int),
    (user.GetDC, w.HDC, w.HWND), (user.ReleaseDC, ctypes.c_int, w.HWND, w.HDC),
    (user.SendInput, w.UINT, w.UINT, POINTER(Input), ctypes.c_int), (user.MapVirtualKeyW, w.UINT, w.UINT, w.UINT),
    (gdi.CreateCompatibleDC, w.HDC, w.HDC), (gdi.DeleteDC, w.BOOL, w.HDC), (gdi.SelectObject, w.HANDLE, w.HDC, w.HANDLE), (gdi.DeleteObject, w.BOOL, w.HANDLE),
    (gdi.CreateDIBSection, w.HANDLE, w.HDC, POINTER(BitmapInfo), w.UINT, POINTER(ctypes.c_void_p), w.HANDLE, w.DWORD),
    (gdi.SetStretchBltMode, ctypes.c_int, w.HDC, ctypes.c_int), (gdi.SetBrushOrgEx, w.BOOL, w.HDC, ctypes.c_int, ctypes.c_int, ctypes.c_void_p),
    (gdi.StretchBlt, w.BOOL, w.HDC, ctypes.c_int, ctypes.c_int, ctypes.c_int, ctypes.c_int, w.HDC, ctypes.c_int, ctypes.c_int, ctypes.c_int, ctypes.c_int, w.DWORD),
    (gdi.GdiFlush, w.BOOL), (kernel.SetThreadExecutionState, w.DWORD, w.DWORD),
):
    function.restype, function.argtypes = result, arguments

try:  # real pixels, whatever the scaling of the display is
    user.SetProcessDpiAwarenessContext.argtypes = [w.HANDLE]
    if not user.SetProcessDpiAwarenessContext(ctypes.c_void_p(-4)):
        user.SetProcessDPIAware()
except AttributeError:
    user.SetProcessDPIAware()

EXTENDED = {KEYS[code][0] for code in (
    'Delete', 'Insert', 'Home', 'End', 'PageUp', 'PageDown', 'ArrowLeft', 'ArrowUp', 'ArrowRight', 'ArrowDown', 'ControlRight', 'AltRight',
    'MetaLeft', 'MetaRight', 'ContextMenu', 'NumLock', 'NumpadDivide', 'PrintScreen')}
BUTTONS = {0: (0x0002, 0x0004), 1: (0x0020, 0x0040), 2: (0x0008, 0x0010)}


class Desktop:
    """One for every thread."""

    def __init__(self):
        self.desktop = None
        self.canvas = None  # (width, height), device context, bitmap, its memory

    def prepare(self) -> str:
        kernel.SetThreadExecutionState(0x80000000 | 0x00000002)  # ES_CONTINUOUS, ES_DISPLAY_REQUIRED
        return ''

    def _follow(self) -> bool:
        """Change to the desktop that has the keyboard now."""
        desktop = user.OpenInputDesktop(0, False, 0x10000000)  # GENERIC_ALL
        if not desktop:
            return False
        if not user.SetThreadDesktop(desktop):
            user.CloseDesktop(desktop)
            return False
        if self.desktop:
            user.CloseDesktop(self.desktop)
        self.desktop = desktop
        return True

    def displays(self) -> list:
        self._follow()
        found = []

        def add(_monitor, _context, area, _data):
            area = area.contents
            found.append({'x': area.left, 'y': area.top, 'width': area.right - area.left, 'height': area.bottom - area.top})
            return True

        user.EnumDisplayMonitors(None, None, MonitorFound(add), 0)
        return sorted(found, key=lambda display: (display['x'] != 0 or display['y'] != 0, display['x'], display['y']))  # the main one first

    def capture(self, display: dict, widest):
        from .helper import fit
        size = fit(display['width'], display['height'], widest)
        screen = user.GetDC(None)
        if not screen:
            return None
        try:
            if not self._canvas(screen, size):
                return None
            _, context, _, memory = self.canvas
            gdi.SetStretchBltMode(context, 4)  # HALFTONE
            gdi.SetBrushOrgEx(context, 0, 0, None)
            if not gdi.StretchBlt(context, 0, 0, *size, screen, display['x'], display['y'], display['width'], display['height'],
                                  0x00CC0020 | 0x40000000):  # SRCCOPY, CAPTUREBLT
                return None
            gdi.GdiFlush()
            return (*size, ctypes.string_at(memory, size[0] * size[1] * 4))
        finally:
            user.ReleaseDC(None, screen)

    def _canvas(self, screen, size: tuple) -> bool:
        if self.canvas and self.canvas[0] == size:
            return True
        if self.canvas:
            gdi.DeleteDC(self.canvas[1])
            gdi.DeleteObject(self.canvas[2])
            self.canvas = None
        # A negative height: the first row is the top one
        info = BitmapInfo(size=40, width=size[0], height=-size[1], planes=1, bits=32)
        memory = ctypes.c_void_p()
        context = gdi.CreateCompatibleDC(screen)
        bitmap = gdi.CreateDIBSection(screen, byref(info), 0, byref(memory), None, 0)
        if not bitmap:
            gdi.DeleteDC(context)
            return False
        gdi.SelectObject(context, bitmap)
        self.canvas = (size, context, bitmap, memory)
        return True

    def _send(self, *events: Input) -> None:
        self._follow()
        user.SendInput(len(events), (Input * len(events))(*events), sizeof(Input))

    @staticmethod
    def _mouse(flags: int, dx: int = 0, dy: int = 0, data: int = 0) -> Input:
        return Input(0, AnyInput(mouse=MouseInput(dx, dy, data & 0xFFFFFFFF, flags, 0, 0)))

    @staticmethod
    def _key(key: int, scan: int, flags: int) -> Input:
        return Input(1, AnyInput(key=KeyInput(key, scan, flags, 0, 0)))

    def move(self, x: int, y: int, buttons) -> None:
        left, top, width, height = (user.GetSystemMetrics(number) for number in (76, 77, 78, 79))  # of all displays together
        # The middle of the pixel, in 65536 steps: MOVE, ABSOLUTE, VIRTUALDESK
        self._send(self._mouse(0x0001 | 0x8000 | 0x4000, ((x - left) * 2 + 1) * 32768 // max(width, 1), ((y - top) * 2 + 1) * 32768 // max(height, 1)))

    def button(self, button: int, down: bool, x: int, y: int) -> None:
        self._send(self._mouse(BUTTONS[button][0 if down else 1]))

    def wheel(self, dx: int, dy: int) -> None:
        if dy:
            self._send(self._mouse(0x0800, data=-dy * 120))
        if dx:
            self._send(self._mouse(0x1000, data=dx * 120))

    def key(self, code: str, key: str, down: bool) -> None:
        number = find(code, key, 0)
        if number is not None:
            flags = (0 if down else 0x0002) | (0x0001 if number in EXTENDED or code == 'NumpadEnter' else 0)
            self._send(self._key(number, user.MapVirtualKeyW(number, 0), flags))

    def type(self, text: str) -> None:
        for character in text:
            if character in '\n\t':
                self._send(*(self._key(0x0D if character == '\n' else 0x09, 0, flags) for flags in (0, 0x0002)))
                continue
            data = character.encode('utf-16-le')
            units = [int.from_bytes(data[index:index + 2], 'little') for index in range(0, len(data), 2)]
            self._send(*(self._key(0, unit, 0x0004 | flags) for flags in (0, 0x0002) for unit in units))  # KEYEVENTF_UNICODE

    def finish(self) -> None:
        pass
