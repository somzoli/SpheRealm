"""A terminal in the browser, for Linux and macOS: chosen instead of the screen, or because a Linux
computer has no desktop that could be shown.

It is a new terminal of the computer with its usual login, so whoever uses it has to have an
account there, and it is listed and logged like any other login.
"""
import asyncio
import logging
import os
import signal
import struct

from . import notice
from .paths import MACOS, WINDOWS
from .shell import OpError, environment

log = logging.getLogger('terminal')
OUTPUT = b'\2'  # kind of the message to the browser; 0 and 1 are of the screen
MAX_WAITING = 1024 * 1024  # bytes a program may leave unread


class Terminal:
    """The terminal of one administrator. send(bytes) passes a message to the browser."""

    def __init__(self, send):
        self.send = send
        self.line = None  # /dev/pts/3
        self.master = None
        self.keyboard = None
        self.task = None

    def start(self, cols: int = 80, rows: int = 24) -> None:
        if WINDOWS:
            raise OpError('Windows does not have this.')
        self.master, slave = os.openpty()
        self.line = os.ttyname(slave)
        self.resize(cols, rows)
        self.task = asyncio.ensure_future(self._run(slave))

    def resize(self, cols: int, rows: int) -> None:
        import fcntl
        import termios
        cols, rows = (min(max(int(value), 1), 1000) for value in (cols, rows))
        fcntl.ioctl(self.master, termios.TIOCSWINSZ, struct.pack('HHHH', rows, cols, 0, 0))

    def input(self, events: list) -> None:
        for event in events:
            if self.keyboard is None or not isinstance(event, dict):
                continue
            if event.get('t') == 'data' and self.keyboard.get_write_buffer_size() < MAX_WAITING:
                self.keyboard.write(str(event.get('data', '')).encode('utf-8', 'replace'))
            elif event.get('t') == 'size':
                self.resize(event.get('cols') or 80, event.get('rows') or 24)

    async def stop(self) -> None:
        if self.task:
            self.task.cancel()
            await asyncio.gather(self.task, return_exceptions=True)

    async def _run(self, slave: int) -> None:
        loop = asyncio.get_running_loop()
        process = output = pump = None
        try:
            # login closes the terminal and opens it again. Because it also stays open here, that is
            # not mistaken for its end.
            reader = asyncio.StreamReader()
            output, _ = await loop.connect_read_pipe(lambda: asyncio.StreamReaderProtocol(reader), os.fdopen(self.master, 'rb', 0))
            self.keyboard, _ = await loop.connect_write_pipe(asyncio.Protocol, os.fdopen(os.dup(self.master), 'wb', 0))
            process = await asyncio.create_subprocess_exec(
                *notice.command('terminal'), stdin=slave, stdout=slave, stderr=slave, start_new_session=True, cwd='/',
                env={'PATH': environment()['PATH'], 'TERM': 'xterm-256color', **({'LANG': 'en_US.UTF-8'} if MACOS else {})})
            pump = asyncio.ensure_future(self._pump(reader))
            await process.wait()
            os.close(slave)
            slave = None
            await asyncio.wait([pump], timeout=2)  # the last words
            await self.send(OUTPUT)  # nothing: it has ended
        except Exception:
            log.exception('Terminal')
            await self.send(OUTPUT)
        finally:
            if pump:
                pump.cancel()
            if self.keyboard:
                self.keyboard.abort()
                self.keyboard = None
            if output:
                output.close()  # hangs up, which ends the programs in it
            else:
                os.close(self.master)
            if slave is not None:
                os.close(slave)
            if process and process.returncode is None:
                asyncio.ensure_future(self._end(process))

    async def _pump(self, reader) -> None:
        try:
            while data := await reader.read(32768):
                await self.send(OUTPUT + data)
        except OSError:
            pass  # how Linux tells the end of a terminal

    @staticmethod
    async def _end(process) -> None:
        for number in (signal.SIGHUP, signal.SIGTERM, signal.SIGKILL):
            try:
                process.send_signal(number)
                await asyncio.wait_for(process.wait(), 3)
                return
            except ProcessLookupError:
                return
            except asyncio.TimeoutError:
                continue


def login() -> int:
    """Runs in the new session: takes the terminal, then becomes the login of the computer."""
    import fcntl
    import termios
    fcntl.ioctl(0, termios.TIOCSCTTY, 0)
    for name in ('SIGPIPE', 'SIGXFSZ'):  # Python ignores them, and every program of the terminal would too
        signal.signal(getattr(signal, name), signal.SIG_DFL)
    try:
        # Nothing else sets the language on macOS, and without it accented letters are damaged.
        os.execvp('login', ['login', '-p'] if MACOS else ['login'])
    except OSError as error:
        print(f'The login program of this computer cannot be started: {error}')
        return 1
