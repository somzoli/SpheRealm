"""A small D-Bus client: calls, signals and passed files, as much as the portal of a Wayland desktop needs.

A connection of our own is needed because the portal ends a session with the connection that asked
for it, so the usual command line programs cannot be used.

Values are written as Python values with a signature. A variant is a pair: ('u', 2). What is read
comes without the signatures of its variants.
"""
import array
import os
import select
import socket
import struct
import threading
import time
from urllib.parse import unquote

CALL, RETURN, ERROR, SIGNAL = 1, 2, 3, 4
NO_REPLY = 1
MAX_MESSAGE = 128 * 1024 * 1024  # of the specification
NUMBERS = {'y': 'B', 'n': 'h', 'q': 'H', 'i': 'i', 'u': 'I', 'x': 'q', 't': 'Q', 'd': 'd', 'h': 'I', 'b': 'I'}
HEADERS = {1: 'path', 2: 'interface', 3: 'member', 4: 'error', 5: 'reply', 6: 'destination', 7: 'sender', 8: 'signature', 9: 'files'}


class DBusError(Exception):
    def __init__(self, name: str, text: str):
        super().__init__(f'{text or name}')
        self.name = name


def split(signature: str) -> list:
    """The complete types of a signature: 'ua{sv}' => ['u', 'a{sv}']"""
    found, start = [], 0
    while start < len(signature):
        end = _end(signature, start)
        found.append(signature[start:end])
        start = end
    return found


def _end(signature: str, position: int) -> int:
    kind = signature[position]
    if kind == 'a':
        return _end(signature, position + 1)
    if kind in '({':
        close = ')' if kind == '(' else '}'
        position += 1
        while signature[position] != close:
            position = _end(signature, position)
    return position + 1


def alignment(kind: str) -> int:
    if kind[0] in '({':
        return 8
    return struct.calcsize(NUMBERS[kind[0]]) if kind[0] in NUMBERS else 1 if kind[0] in 'gv' else 4


def pack(signature: str, values, data: bytearray = None) -> bytearray:
    data = bytearray() if data is None else data
    for kind, value in zip(split(signature), values):
        data.extend(bytes(-len(data) % alignment(kind)))
        if kind in NUMBERS:
            data.extend(struct.pack('<' + NUMBERS[kind], value))
        elif kind in 'so':
            text = value.encode()
            data.extend(struct.pack('<I', len(text)) + text + b'\0')
        elif kind == 'g':
            data.extend(bytes([len(value)]) + value.encode() + b'\0')
        elif kind == 'v':
            pack('g', [value[0]], data)
            pack(value[0], [value[1]], data)
        elif kind[0] == 'a':
            place = len(data)
            data.extend(bytes(4))
            data.extend(bytes(-len(data) % alignment(kind[1:])))
            start = len(data)
            for item in value.items() if isinstance(value, dict) else value:
                pack(kind[1:], [item], data)
            struct.pack_into('<I', data, place, len(data) - start)
        else:  # a structure, or an entry of a dictionary
            pack(kind[1:-1], value, data)
    return data


class Reader:
    def __init__(self, data: bytes, order: str = '<', position: int = 0):
        self.data, self.order, self.position = data, order, position

    def read(self, signature: str) -> list:
        return [self._one(kind) for kind in split(signature)]

    def _take(self, count: int) -> bytes:
        self.position += count
        if self.position > len(self.data):
            raise ValueError('The message is too short')
        return self.data[self.position - count:self.position]

    def _one(self, kind: str):
        self.position += -self.position % alignment(kind)
        if kind in NUMBERS:
            value, = struct.unpack(self.order + NUMBERS[kind], self._take(alignment(kind)))
            return bool(value) if kind == 'b' else value
        if kind in 'sog':
            length = self._one('y' if kind == 'g' else 'u')
            return self._take(length + 1)[:-1].decode()
        if kind == 'v':
            return self._one(self._one('g'))
        if kind[0] == 'a':
            length = self._one('u')
            self.position += -self.position % alignment(kind[1:])
            end = self.position + length
            items = []
            while self.position < end:
                items.append(self._one(kind[1:]))
            return dict(items) if kind[1] == '{' else items
        return tuple(self.read(kind[1:-1]))


def user_bus() -> str:
    folder = os.environ.get('XDG_RUNTIME_DIR') or f'/run/user/{os.getuid()}'
    return os.environ.get('DBUS_SESSION_BUS_ADDRESS') or f'unix:path={folder}/bus'


def connect(addresses: str) -> socket.socket:
    problem = OSError('The address of the D-Bus of the user is not known')
    for address in addresses.split(';'):
        transport, _, rest = address.partition(':')
        options = dict(part.split('=', 1) for part in rest.split(',') if '=' in part)
        place = unquote(options['path']) if 'path' in options else '\0' + unquote(options['abstract']) if 'abstract' in options else None
        if transport != 'unix' or not place:
            continue
        connection = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        try:
            connection.settimeout(10)
            connection.connect(place)
            return connection
        except OSError as error:
            connection.close()
            problem = error
    raise problem


class Bus:
    """Any thread may use tell(), but only one of them the rest."""

    def __init__(self, addresses: str = ''):
        self.socket = connect(addresses or user_bus())
        self.serial = 0
        self.sending = threading.Lock()
        self.data = bytearray()
        self.files = []  # that came, but whose message was not read yet
        self.signals = []  # that nobody has asked for yet
        self._log_in()
        self.name, = self.call('org.freedesktop.DBus', '/org/freedesktop/DBus', 'org.freedesktop.DBus', 'Hello')

    def _log_in(self) -> None:
        self.socket.sendall(b'\0AUTH EXTERNAL ' + str(os.getuid()).encode().hex().encode() + b'\r\n')
        for expected, answer in ((b'OK', b'NEGOTIATE_UNIX_FD\r\n'), (b'AGREE_UNIX_FD', b'BEGIN\r\n')):
            line = b''
            while not line.endswith(b'\r\n'):
                byte = self.socket.recv(1)
                if not byte:
                    raise ConnectionError('The D-Bus of the user has closed the connection')
                line += byte
            if not line.startswith(expected):
                raise ConnectionError('The D-Bus of the user does not accept the connection')
            self.socket.sendall(answer)
        self.socket.settimeout(None)

    def _send(self, destination: str, path: str, interface: str, member: str, signature: str, values, flags: int) -> int:
        body = pack(signature, values)
        headers = [(1, ('o', path)), (2, ('s', interface)), (3, ('s', member)), (6, ('s', destination))]
        if signature:
            headers.append((8, ('g', signature)))
        with self.sending:
            self.serial += 1
            head = pack('yyyyuua(yv)', [ord('l'), CALL, flags, 1, len(body), self.serial, headers])
            head.extend(bytes(-len(head) % 8))
            self.socket.sendall(head + body)
            return self.serial

    def tell(self, destination: str, path: str, interface: str, member: str, signature: str = '', *values) -> None:
        """A call without waiting for its answer."""
        self._send(destination, path, interface, member, signature, values, NO_REPLY)

    def call(self, destination: str, path: str, interface: str, member: str, signature: str = '', *values, timeout: float = 25) -> list:
        serial = self._send(destination, path, interface, member, signature, values, 0)
        deadline = time.monotonic() + timeout
        while True:
            message = self._receive(deadline)
            if message is None:
                raise TimeoutError(f'{member} was not answered')
            if message['type'] == SIGNAL:
                self.signals.append(message)
            elif message.get('reply') == serial:
                if message['type'] == ERROR:
                    raise DBusError(message.get('error', ''), str(message['body'][0]) if message['body'] else '')
                return message['body']

    def listen(self, rule: str) -> None:
        self.call('org.freedesktop.DBus', '/org/freedesktop/DBus', 'org.freedesktop.DBus', 'AddMatch', 's', rule)

    def signal(self, wanted, timeout: float = 0):
        """The first signal wanted(message) is true for, or None. Others that came until then are dropped."""
        deadline = time.monotonic() + timeout
        while True:
            message = self.signals.pop(0) if self.signals else self._receive(deadline)
            if message is None:
                return None
            if message['type'] == SIGNAL and wanted(message):
                return message

    def _receive(self, deadline: float):
        """The next message, or None."""
        while True:
            message = self._next()
            if message:
                return message
            if not select.select([self.socket], [], [], max(0, deadline - time.monotonic()))[0]:
                return None
            data, extra, _, _ = self.socket.recvmsg(65536, socket.CMSG_SPACE(64 * 4))
            if not data:
                raise ConnectionError('The desktop of the user has ended.')
            for level, kind, content in extra:
                if (level, kind) == (socket.SOL_SOCKET, socket.SCM_RIGHTS):
                    files = array.array('i')
                    files.frombytes(content[:len(content) - len(content) % files.itemsize])
                    self.files.extend(files)
            self.data.extend(data)

    def _next(self):
        """A message out of the data that is here already, or None."""
        if len(self.data) < 16:
            return None
        order = '<' if self.data[0] == ord('l') else '>'
        body, _, headers = struct.unpack_from(order + 'III', self.data, 4)
        start = 16 + headers + -headers % 8
        if start + body > MAX_MESSAGE:
            raise ValueError('The message is too long')
        if len(self.data) < start + body:
            return None
        data = bytes(self.data[:start + body])
        del self.data[:start + body]
        message = {'type': data[1], **{HEADERS[number]: value for number, value in Reader(data[:start], order, 12).read('a(yv)')[0] if number in HEADERS}}
        message['body'] = Reader(data[start:], order).read(message.get('signature', ''))
        count = message.get('files', 0)
        message['files'], self.files = self.files[:count], self.files[count:]
        # A file is told by its place in the list. Nothing here gets more than one.
        if message['files'] and message.get('signature') == 'h':
            message['body'] = message['files']
        return message
