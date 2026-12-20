"""A WebSocket client (RFC 6455) with asyncio."""
import asyncio
import base64
import hashlib
import os
import struct
from urllib.parse import urlsplit

TEXT, BINARY, CLOSE, PING, PONG = 1, 2, 8, 9, 10
MAX_MESSAGE = 4 * 1024 * 1024


class Closed(Exception):
    pass


class WebSocket:
    def __init__(self, reader, writer):
        self.reader, self.writer = reader, writer
        self.sending = asyncio.Lock()

    @classmethod
    async def connect(cls, url: str, context, timeout: float = 20) -> 'WebSocket':
        parts = urlsplit(url)
        secure = parts.scheme == 'wss'
        port = parts.port or (443 if secure else 80)
        reader, writer = await asyncio.wait_for(
            asyncio.open_connection(parts.hostname, port, ssl=context if secure else None), timeout)
        try:
            key = base64.b64encode(os.urandom(16)).decode()
            writer.write((
                f'GET {parts.path}?{parts.query} HTTP/1.1\r\nHost: {parts.netloc}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n'
                f'Sec-WebSocket-Key: {key}\r\nSec-WebSocket-Version: 13\r\nUser-Agent: SpheRealm-Agent\r\n\r\n').encode())
            head = (await asyncio.wait_for(reader.readuntil(b'\r\n\r\n'), timeout)).decode('latin-1').split('\r\n')
            headers = {name.strip().lower(): value.strip() for name, _, value in (line.partition(':') for line in head[1:])}
            expected = base64.b64encode(hashlib.sha1((key + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').encode()).digest()).decode()
            if head[0].split(' ')[1] != '101' or headers.get('sec-websocket-accept') != expected:
                raise Closed(f'The gateway answered: {head[0]}')
        except BaseException:
            writer.close()
            raise
        return cls(reader, writer)

    async def _frame(self) -> tuple:
        first, second = await self.reader.readexactly(2)
        length = second & 0x7F
        if length == 126:
            length, = struct.unpack('>H', await self.reader.readexactly(2))
        elif length == 127:
            length, = struct.unpack('>Q', await self.reader.readexactly(8))
        if length > MAX_MESSAGE or second & 0x80:
            raise Closed('Wrong frame')
        return first & 0x80, first & 0x0F, await self.reader.readexactly(length)

    async def receive(self, timeout: float) -> tuple:
        """The next message: (TEXT or BINARY, bytes)."""
        kind, parts = None, []
        while True:
            try:
                final, opcode, data = await asyncio.wait_for(self._frame(), timeout)
            except (asyncio.IncompleteReadError, OSError) as error:
                raise Closed(str(error)) from None
            except asyncio.TimeoutError:
                raise Closed('The gateway is silent') from None
            if opcode == PING:
                await self.send(data, PONG)
            elif opcode == CLOSE:
                raise Closed(data[2:].decode('utf-8', 'replace') or 'Closed by the gateway')
            elif opcode != PONG:
                kind = opcode or kind
                parts.append(data)
                if sum(map(len, parts)) > MAX_MESSAGE:
                    raise Closed('The message is too long')
                if final:
                    return kind, b''.join(parts)

    async def send(self, data: bytes, opcode: int = TEXT) -> None:
        length = len(data)
        head = bytes([0x80 | opcode])
        if length < 126:
            head += bytes([0x80 | length])
        elif length < 65536:
            head += bytes([0x80 | 126]) + struct.pack('>H', length)
        else:
            head += bytes([0x80 | 127]) + struct.pack('>Q', length)
        mask = os.urandom(4)
        stream = (mask * (length // 4 + 1))[:length]
        masked = (int.from_bytes(data, 'big') ^ int.from_bytes(stream, 'big')).to_bytes(length, 'big')
        async with self.sending:
            try:
                self.writer.write(head + mask + masked)
                await self.writer.drain()
            except OSError as error:
                raise Closed(str(error)) from None

    def close(self) -> None:
        self.writer.close()
