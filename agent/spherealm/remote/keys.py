"""Keys that do not type a character. KeyboardEvent.code => (Windows, macOS, X11).

Windows: virtual key. macOS: virtual key code. X11: keysym.
"""
KEYS = {
    'Enter': (0x0D, 36, 0xFF0D), 'NumpadEnter': (0x0D, 76, 0xFF8D), 'Escape': (0x1B, 53, 0xFF1B), 'Backspace': (0x08, 51, 0xFF08),
    'Tab': (0x09, 48, 0xFF09), 'Space': (0x20, 49, 0x20), 'Delete': (0x2E, 117, 0xFFFF), 'Insert': (0x2D, 114, 0xFF63),
    'Home': (0x24, 115, 0xFF50), 'End': (0x23, 119, 0xFF57), 'PageUp': (0x21, 116, 0xFF55), 'PageDown': (0x22, 121, 0xFF56),
    'ArrowLeft': (0x25, 123, 0xFF51), 'ArrowUp': (0x26, 126, 0xFF52), 'ArrowRight': (0x27, 124, 0xFF53), 'ArrowDown': (0x28, 125, 0xFF54),
    'ShiftLeft': (0xA0, 56, 0xFFE1), 'ShiftRight': (0xA1, 60, 0xFFE2), 'ControlLeft': (0xA2, 59, 0xFFE3), 'ControlRight': (0xA3, 62, 0xFFE4),
    'AltLeft': (0xA4, 58, 0xFFE9), 'AltRight': (0xA5, 61, 0xFFEA), 'MetaLeft': (0x5B, 55, 0xFFEB), 'MetaRight': (0x5C, 54, 0xFFEC),
    'CapsLock': (0x14, 57, 0xFFE5), 'ContextMenu': (0x5D, 110, 0xFF67), 'PrintScreen': (0x2C, 105, 0xFF61),
    'Pause': (0x13, 113, 0xFF13), 'ScrollLock': (0x91, 107, 0xFF14), 'NumLock': (0x90, 71, 0xFF7F),
    'Minus': (0xBD, 27, 0x2D), 'Equal': (0xBB, 24, 0x3D), 'BracketLeft': (0xDB, 33, 0x5B), 'BracketRight': (0xDD, 30, 0x5D),
    'Backslash': (0xDC, 42, 0x5C), 'Semicolon': (0xBA, 41, 0x3B), 'Quote': (0xDE, 39, 0x27), 'Backquote': (0xC0, 50, 0x60),
    'Comma': (0xBC, 43, 0x2C), 'Period': (0xBE, 47, 0x2E), 'Slash': (0xBF, 44, 0x2F), 'IntlBackslash': (0xE2, 10, 0x3C),
    'NumpadAdd': (0x6B, 69, 0xFFAB), 'NumpadSubtract': (0x6D, 78, 0xFFAD), 'NumpadMultiply': (0x6A, 67, 0xFFAA),
    'NumpadDivide': (0x6F, 75, 0xFFAF), 'NumpadDecimal': (0x6E, 65, 0xFFAE),
}
for number, code in enumerate((122, 120, 99, 118, 96, 97, 98, 100, 101, 109, 103, 111)):
    KEYS[f'F{number + 1}'] = (0x70 + number, code, 0xFFBE + number)
for number, code in enumerate((29, 18, 19, 20, 21, 23, 22, 26, 28, 25)):
    KEYS[f'Digit{number}'] = (0x30 + number, code, 0x30 + number)
for number, code in enumerate((82, 83, 84, 85, 86, 87, 88, 89, 91, 92)):
    KEYS[f'Numpad{number}'] = (0x60 + number, code, 0xFFB0 + number)
for letter, code in zip('ABCDEFGHIJKLMNOPQRSTUVWXYZ', (0, 11, 8, 2, 14, 3, 5, 4, 34, 38, 40, 37, 46, 45, 31, 35, 12, 15, 1, 17, 32, 9, 13, 7, 16, 6)):
    KEYS[f'Key{letter}'] = (ord(letter), code, ord(letter.lower()))

SHIFT = ('ShiftLeft', 'ShiftRight')
CONTROL = ('ControlLeft', 'ControlRight')
ALT = ('AltLeft', 'AltRight')
META = ('MetaLeft', 'MetaRight')
MODIFIERS = SHIFT + CONTROL + ALT + META


def find(code: str, key: str, system: int):
    """Number of a key, or None. A letter counts by what is printed on it, not by its place: Ctrl+Z
    must not become Ctrl+Y because one of the keyboards is Hungarian."""
    if len(key) == 1 and key.isascii() and key.isalpha():
        code = f'Key{key.upper()}'
    elif len(key) == 1 and key.isascii() and key.isdigit() and not code.startswith('Numpad'):
        code = f'Digit{key}'
    return KEYS[code][system] if code in KEYS else None
