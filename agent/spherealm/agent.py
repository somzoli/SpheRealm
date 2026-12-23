"""Keeps a connection to the gateway of the panel and answers what comes through it.

The agent only connects outwards, to port 443 of the panel, and listens on no port of its own.
"""
import asyncio
import json
import logging
import logging.handlers
import os
import random
import socket
import struct
import time

from . import update
from .api import Api, ApiError, require_tls, tls
from .notice import REFRESH, Notice, command
from .ops import OPS, files
from .ops.system import addresses, os_name
from .paths import DATA, WINDOWS, load_config, name_program, read_versions, save_config
from .screen import Screen, clean_up, no_desktop, secure_attention
from .shell import OpError
from .terminal import Terminal
from .ws import BINARY, TEXT, Closed, WebSocket

log = logging.getLogger('agent')

CHECK_EVERY = 3600
TELL_EVERY = 900  # seconds between the data the panel keeps for the time this computer is off
SILENCE = 90  # seconds without a ping from the gateway
TRY_FOR = 300  # seconds an update has to connect to the panel
QUIET_OPS = ('file.chunk', 'file.read')
STARTS = ('screen.start', 'terminal.start')
SCREEN_OPS = ('screen.start', 'screen.stop', 'screen.secure', 'terminal.start', 'terminal.stop')  # they need the connection


class Restart(Exception):
    pass


class Agent:
    def __init__(self):
        self.config = load_config()
        self.api = Api(self.config)
        self.notice = Notice()
        self.socket = None
        self.sessions = {}  # id => name of the administrator
        self.streams = {}  # id of a session => number of its binary messages
        self.screens = {}  # id of a session => Screen
        self.terminals = {}  # id of a session => Terminal
        self.starting = set()  # sessions whose screen or terminal is about to start
        self.visible = set()  # sessions the user is told about until they end: files and desktops
        self.telling = asyncio.Lock()
        self.tunnels = {}  # number => writer of the local connection
        self.tasks = set()
        self.offer = None
        self.problem = None
        self.started = time.monotonic()

    def start(self, coroutine) -> None:
        task = asyncio.ensure_future(coroutine)
        self.tasks.add(task)
        task.add_done_callback(self.tasks.discard)

    # ---------------------------------------------------------------- Connection

    async def run(self) -> None:
        wait = 1
        while True:
            try:
                answer = await asyncio.to_thread(self.check_in)
                require_tls(answer['gateway'])
                self.socket = await WebSocket.connect(answer['gateway'], tls(self.config.get('ca')))
                log.info('Connected to the panel')
                if update.is_trying():
                    log.info('The update works')
                await asyncio.to_thread(update.confirm)
                connected = time.monotonic()
                try:
                    await self.serve()
                finally:
                    # Copies of one computer have the same identity and push each other out. That
                    # must not become a race, so the wait only starts again after a lasting connection.
                    if time.monotonic() - connected > 60:
                        wait = 1
            except (ApiError, Closed, OSError, asyncio.TimeoutError, asyncio.IncompleteReadError, ValueError, KeyError) as error:
                log.warning('%s', error)
                if getattr(error, 'status', 0) == 401:
                    wait = 300  # removed in the panel; it may also be restored from a backup
            finally:
                await self.disconnected()
            if update.is_trying() and time.monotonic() - self.started > TRY_FOR:
                raise Restart  # goes back to the previous version
            await asyncio.sleep(wait + random.random() * wait)
            wait = min(wait * 2, 60)

    def check_in(self) -> dict:
        agent, python = read_versions()
        answer = self.api.post('check-in', {
            'hostname': socket.gethostname(), 'os': os_name(), 'addresses': addresses(), 'agent': agent or 'dev', 'python': python or 'dev',
            'problem': self.problem or (f'The update to {update.failed()} did not work.' if update.failed() else None),
        })
        self.offer = answer.get('update')
        new = {key: answer.get(key) for key in ('notice', 'ca')}
        if any(self.config.get(key) != value for key, value in new.items()):
            tls(new['ca'])  # a damaged certificate must not lock this computer out
            self.config.update(new)
            save_config(self.config)
        return answer

    async def serve(self) -> None:
        helpers = [asyncio.ensure_future(task) for task in (self.keep_updated(), self.keep_notice(), self.keep_known(), self.receive())]
        try:
            done, _ = await asyncio.wait(helpers, return_when=asyncio.FIRST_COMPLETED)
            for task in done:
                task.result()
        finally:
            for task in helpers:
                task.cancel()
            await asyncio.gather(*helpers, return_exceptions=True)

    async def disconnected(self) -> None:
        for session in list(self.sessions):
            await self.end_session(session)
        for number in list(self.tunnels):
            self.close_tunnel(number)
        if self.socket:
            self.socket.close()
            self.socket = None

    async def receive(self) -> None:
        while True:
            kind, data = await self.socket.receive(SILENCE)
            if kind == BINARY:
                writer = self.tunnels.get(struct.unpack('>I', data[:4])[0])
                if writer:
                    writer.write(data[4:])
                continue
            message = json.loads(data)
            action = message['t']
            if action == 'req':
                self.start(self.answer(message))
            elif action == 'input':
                # Here and not in a task, so the keys keep their order. Never logged: it contains passwords.
                target = self.screens.get(message['s']) or self.terminals.get(message['s'])
                if target:
                    target.input(message['e'])
            elif action == 'open':
                self.start(self.begin_session(message))
            elif action == 'close':
                self.start(self.end_session(message['s']))
            elif action == 'tunnel':
                self.start(self.open_tunnel(message['n'], message['port']))
            elif action == 'tunnel-end':
                self.close_tunnel(message['n'])
            elif action == 'check':
                self.start(self.check_now())

    async def send(self, **message) -> None:
        if self.socket:
            try:
                await self.socket.send(json.dumps(message).encode(), TEXT)
            except Closed:
                pass  # receive() notices it too

    # ------------------------------------------------------------------ Sessions

    async def begin_session(self, message: dict) -> None:
        log.info('%s connected (%s)', message['user'], message['kind'])
        self.sessions[message['s']] = message['user']
        self.streams[message['s']] = message.get('n')
        if message['kind'] == 'desktop':  # RDP, VNC or SSH
            self.visible.add(message['s'])
            await self.refresh_notice()
        # Looking at the computer in the panel does not concern its user: see tell_user().
        await self.send(t='opened', s=message['s'], notice='')

    async def tell_user(self, session: str) -> None:
        """Before the files, the screen or a terminal are used, and after it. The administrator gets to know whether it worked."""
        notice = await self.refresh_notice()
        await self.send(t='notice', s=session, notice=notice if session in self.used() else '')

    def used(self) -> set:
        """Sessions the user of the computer has to know about."""
        return {*self.visible, *self.starting, *self.screens, *self.terminals}

    async def end_session(self, session: str) -> None:
        user = self.sessions.pop(session, None)
        if user is None:
            return
        log.info('%s disconnected', user)
        self.streams.pop(session, None)
        self.visible.discard(session)
        await self.stop_screen(session)
        await self.stop_terminal(session)
        await asyncio.to_thread(files.forget, session)
        await self.refresh_notice()

    async def refresh_notice(self) -> str:
        text = self.config.get('notice') or 'This computer is being accessed remotely.'
        async with self.telling:  # two at once would open two windows
            used = self.used()
            people = sorted({user for session, user in self.sessions.items() if session in used})
            self.notice.own = {terminal.line for terminal in self.terminals.values()}
            try:
                return await asyncio.to_thread(self.notice.update, people, text)
            except Exception as error:  # the administrator has to know that the user was not told
                log.exception('Notice')
                return f'The notice cannot be shown: {error}'

    async def keep_notice(self) -> None:
        while True:
            await asyncio.sleep(REFRESH)
            if self.sessions:
                await self.refresh_notice()

    async def keep_known(self) -> None:
        """Tell the panel about this computer, so it can show the last known data while it is off."""
        await asyncio.sleep(random.uniform(2, 20))  # every computer comes back at once after the gateway was restarted
        while True:
            try:
                info = await asyncio.to_thread(OPS['system.info'])
                await asyncio.to_thread(self.api.post, 'data', {'name': 'system.info', 'data': info})
            except Exception as error:  # the connection goes on without it
                log.warning('The panel did not get the data of this computer: %s', error)
            await asyncio.sleep(TELL_EVERY)

    def stream(self, session: str):
        """A function that sends bytes to the browser of a session."""
        number = self.streams.get(session)
        if number is None:
            raise OpError('The gateway of the panel is too old for this: restart it on the server.')
        head = struct.pack('>I', number)

        async def send(data: bytes) -> None:
            if self.socket:
                try:
                    await self.socket.send(head + data, BINARY)
                except Closed:
                    pass  # receive() notices it too

        return send

    async def start_screen(self, session: str, display: int = 0, quality: str = 'balanced') -> dict:
        """Tells why a terminal has to be used instead, if there is no desktop that can be shown."""
        send = self.stream(session)
        await self.stop_terminal(session)
        if session not in self.screens:
            reason = await asyncio.to_thread(no_desktop)
            if reason:
                return {'terminal': reason}
            if session not in self.sessions:
                raise OpError('The session is over.')
            self.screens.setdefault(session, Screen(send))
        self.screens[session].start(display=int(display), quality=str(quality))
        return {}

    async def start_terminal(self, session: str, cols: int = 80, rows: int = 24) -> None:
        send = self.stream(session)
        await self.stop_screen(session)
        await self.stop_terminal(session)
        if session not in self.sessions:
            raise OpError('The session is over.')
        terminal = Terminal(send)
        terminal.start(cols, rows)
        self.terminals[session] = terminal

    async def stop_terminal(self, session: str) -> None:
        terminal = self.terminals.pop(session, None)
        if terminal:
            await terminal.stop()

    async def stop_screen(self, session: str) -> None:
        screen = self.screens.pop(session, None)
        if screen:
            await screen.stop()

    async def answer(self, message: dict) -> None:
        reply = {'t': 'res', 's': message['s'], 'id': message['id'], 'ok': False}
        user = self.sessions.get(message['s'])
        operation, args = message.get('op'), message.get('args') or {}
        try:
            if user is None:
                raise OpError('The session is over.')
            if operation not in OPS and operation not in SCREEN_OPS:
                raise OpError('This agent does not know this operation, it has to be updated.')
            args.pop('session', None)
            if operation in files.NEEDS_SESSION:
                args['session'] = message['s']
            if operation not in QUIET_OPS:
                hidden = {key: value for key, value in args.items() if key not in ('data', 'password', 'session')}
                log.info('%s: %s %s', user, operation, json.dumps(hidden, ensure_ascii=False)[:500])
            if operation in STARTS:
                self.starting.add(message['s'])
                await self.tell_user(message['s'])
            elif operation.startswith('file.') and message['s'] not in self.visible:
                self.visible.add(message['s'])
                await self.tell_user(message['s'])
            if operation == 'screen.start':
                reply['data'] = await self.start_screen(message['s'], **args)
            elif operation == 'screen.stop':
                await self.stop_screen(message['s'])
                await self.tell_user(message['s'])
            elif operation == 'terminal.start':
                await self.start_terminal(message['s'], **args)
            elif operation == 'terminal.stop':
                await self.stop_terminal(message['s'])
                await self.tell_user(message['s'])
            elif operation == 'screen.secure':
                await asyncio.to_thread(secure_attention)
            else:
                reply['data'] = await asyncio.to_thread(OPS[operation], **args)
            reply['ok'] = True
        except (OpError, OSError) as error:
            reply['error'] = str(error) or 'It did not work.'
        except Exception as error:
            log.exception('%s', operation)
            reply['error'] = f'{type(error).__name__}: {error}'
        finally:
            if operation in STARTS:
                self.starting.discard(message['s'])
        await self.send(**reply)

    # ------------------------------------------------------------------- Tunnels

    async def open_tunnel(self, number: int, port: int) -> None:
        """Connect the gateway to a service of this computer, so RDP, VNC and SSH need no open port."""
        try:
            reader, writer = await asyncio.wait_for(asyncio.open_connection('127.0.0.1', int(port)), 5)
        except (OSError, asyncio.TimeoutError):
            await self.send(t='tunnel-open', n=number, ok=False, error=f'Nothing answers on port {port} of the computer.')
            return
        self.tunnels[number] = writer
        head = struct.pack('>I', number)
        try:
            await self.send(t='tunnel-open', n=number, ok=True)
            while data := await reader.read(65536):
                await self.socket.send(head + data, BINARY)
        except (OSError, Closed, AttributeError):
            pass
        if self.close_tunnel(number):
            await self.send(t='tunnel-end', n=number)

    def close_tunnel(self, number: int) -> bool:
        writer = self.tunnels.pop(number, None)
        if writer:
            writer.close()
        return writer is not None

    # ------------------------------------------------------------------- Updates

    async def check_now(self) -> None:
        try:
            await asyncio.to_thread(self.check_in)
        except (ApiError, OSError, ValueError) as error:
            log.warning('%s', error)

    async def keep_updated(self) -> None:
        checked = time.monotonic()
        # Not every computer at once, unless an administrator asked for it.
        due = time.monotonic() + random.uniform(30, 900)
        while True:
            await asyncio.sleep(2)
            if time.monotonic() - checked > CHECK_EVERY:
                checked = time.monotonic()
                await self.check_now()
            offer = self.offer
            if not offer or self.sessions or not (offer.get('now') or time.monotonic() > due):
                continue
            self.offer = None
            restart = False
            try:
                restart = await asyncio.to_thread(update.apply, self.api, offer)
                self.problem = None
            except Exception as error:  # whatever it is, this version goes on
                self.problem = f'Update: {error}'
                log.warning('%s', self.problem)
                await self.check_now()
                self.offer = None  # again with the next regular check
            if restart:
                raise Restart


def run() -> int:
    if not WINDOWS:
        os.umask(0o022)
    handler = logging.handlers.RotatingFileHandler(DATA / 'agent.log', maxBytes=5_000_000, backupCount=3, encoding='utf-8')
    logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s', handlers=[handler])
    try:
        if name_program():
            logging.shutdown()
            program = command('run')
            os.execv(program[0], program)  # the same process, under its new name
    except OSError as error:
        log.warning('The agent keeps the name of Python: %s', error)
    log.info('Started, version %s with Python %s', *read_versions())
    clean_up()
    try:
        asyncio.run(Agent().run())
    except Restart:
        log.info('Restarting')
        # Threads that still wait for a program must not hold it up.
        logging.shutdown()
        os._exit(0)
    except KeyboardInterrupt:
        pass
    return 0
