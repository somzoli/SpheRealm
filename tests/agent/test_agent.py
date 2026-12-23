"""Tests of the agent. Run with: python3 -m unittest discover -s tests/agent

They only touch temporary folders and processes of their own. Where a protection is tested, the
function that would do the harm is replaced, so a broken protection cannot do any.
"""
import asyncio
import base64
import io
import json
import os
import socket
import subprocess
import sys
import struct
import tarfile
import tempfile
import threading
import time
import unittest
import zlib
from pathlib import Path
from unittest import mock

SOURCE = Path(__file__).resolve().parents[2] / 'agent'
sys.dont_write_bytecode = True
sys.path.insert(0, str(SOURCE))

from spherealm import agent, api, notice, paths, screen, service, shell, terminal, update  # noqa: E402
from spherealm.ops import OPS, certificates, details, files, processes, system  # noqa: E402
from spherealm.remote import helper, keys  # noqa: E402
from spherealm.shell import OpError  # noqa: E402


class FakeDesktop:
    """Records what would happen to the mouse and the keyboard."""

    def __init__(self):
        self.done = []

    def __getattr__(self, name):
        return lambda *args: self.done.append((name, *(set(arg) if isinstance(arg, set) else arg for arg in args)))


class ScreenTest(unittest.TestCase):
    @staticmethod
    def put_together(canvas, width, parts):
        for x, y, part_width, part_height, data in parts:
            pixels = zlib.decompress(data)
            for row in range(part_height):
                start = ((y + row) * width + x) * 4
                canvas[start:start + part_width * 4] = pixels[row * part_width * 4:(row + 1) * part_width * 4]

    def test_only_changes_are_sent_and_give_the_same_picture(self):
        width, height = 1000, 701  # not a multiple of a tile
        picture = bytearray(os.urandom(width * height * 4))
        encoder, canvas = helper.Encoder(), bytearray(len(picture))
        first = encoder.encode(width, height, bytes(picture))
        self.assertTrue(all(len(part[4]) < screen.MAX_MESSAGE - 100 for part in first))
        self.put_together(canvas, width, first)
        self.assertEqual(picture, canvas)
        self.assertEqual([], encoder.encode(width, height, bytes(picture)))

        for x, y in ((0, 0), (999, 700), (500, 333), (63, 400), (64, 431)):
            picture[(y * width + x) * 4] ^= 0xFF
        parts = encoder.encode(width, height, bytes(picture))
        self.assertLess(sum(part[2] * part[3] for part in parts), width * height / 4)
        self.put_together(canvas, width, parts)
        self.assertEqual(picture, canvas)
        self.assertEqual(width * height // 2, sum(part[2] * part[3] for part in encoder.encode(width // 2, height, bytes(width * height * 2))))

    def test_keys_do_not_stay_pressed(self):
        desktop = FakeDesktop()
        pressed = helper.Pressed(desktop)
        area = (100, 50, 200, 100)
        pressed.handle({'t': 'button', 'b': 0, 'down': True, 'x': 1, 'y': 5}, area)
        self.assertEqual([('move', 299, 149, set()), ('button', 0, True, 299, 149)], desktop.done)
        desktop.done.clear()
        for code in ('ControlLeft', 'AltRight'):
            pressed.handle({'t': 'key', 'code': code, 'key': '', 'down': True}, area)
        pressed.handle({'t': 'type', 'text': '@'}, area)  # Alt Gr: not a shortcut
        self.assertEqual([('key', 'ControlLeft', '', False), ('key', 'AltRight', '', False), ('type', '@')], desktop.done[2:])
        desktop.done.clear()
        pressed.handle({'t': 'key', 'code': 'ShiftLeft', 'key': 'Shift', 'down': True}, area)
        pressed.release()
        self.assertEqual([('key', 'ShiftLeft', 'Shift', False), ('button', 0, False, 299, 149), ('finish',)], desktop.done[1:])

    def test_letter_of_a_shortcut_counts_not_its_place(self):
        self.assertEqual(ord('Z'), keys.find('KeyY', 'z', 0))
        self.assertEqual(6, keys.find('KeyY', 'z', 1))
        self.assertIsNone(keys.find('Nothing', '', 0))

    def test_only_the_helper_with_the_token_is_accepted(self):
        sent = []

        class Helper:
            def __init__(self, desktop, order):
                self.order = order

            def start(self):
                async def connect():
                    for token in ('wrong', self.order['token']):
                        reader, writer = await asyncio.open_connection('127.0.0.1', self.order['port'])
                        writer.write(struct.pack('>I', len(token)) + token.encode())
                        if token == 'wrong':
                            assert await reader.read() == b''
                    sent.append(await screen.read_message(reader))
                    writer.write(struct.pack('>I', 3) + b'\x01ab')
                    error = b'\x00{"error": "No screen"}'
                    writer.write(struct.pack('>I', len(error)) + error)
                    await writer.drain()
                    writer.close()
                threading.Thread(target=lambda: asyncio.run(connect()), daemon=True).start()

            def forget_token(self):
                pass

            clean = forget_token

        async def scenario():
            got = []

            async def send(data):
                got.append(data)
            view = screen.Screen(send)
            with mock.patch.object(screen, 'find_desktop', lambda: {}), mock.patch.object(screen, 'Helper', Helper), \
                    mock.patch.object(screen, 'LINUX', False):
                view.start(display=0, quality='fast')
                for _ in range(500):
                    if view.writer is None:
                        await asyncio.sleep(0.01)
                view.input([{'t': 'ack'}])
                await asyncio.wait_for(view.task, 10)
            return got

        self.assertEqual([b'\x01ab', b'\x00{"error": "No screen"}'], asyncio.run(scenario()))
        self.assertEqual([b'[{"t": "ack"}]'], sent)

    def test_refusal_of_the_user_is_not_asked_again(self):
        got, tries = [], []

        async def send(data):
            got.append(json.loads(data[1:]))

        async def refused(_view):
            tries.append(1)
            raise screen.Final('No')
        with mock.patch.object(screen.Screen, '_once', refused), mock.patch.object(screen, 'LINUX', True), \
                mock.patch.object(screen.time, 'monotonic', mock.Mock(side_effect=range(0, 1000, 60))):
            asyncio.run(screen.Screen(send)._run())
        self.assertEqual(([1], [{'error': 'No', 'terminal': True}]), (tries, got))

    def test_desktop_without_a_way_to_show_it_is_told(self):
        wayland = {'id': 'a', 'uid': 1000, 'variables': {'DISPLAY': ':0', 'WAYLAND_DISPLAY': 'wayland-0'}}
        with mock.patch.multiple(screen, LINUX=True, MACOS=False, WINDOWS=False):
            with mock.patch.object(screen.notice, 'desktops', list):
                with self.assertRaisesRegex(OpError, 'Nobody'):
                    screen.find_desktop()
                self.assertIn('Nobody', screen.no_desktop())
            xorg = {'id': 'b', 'uid': 1001, 'variables': {'DISPLAY': ':1'}}
            for found, chosen in (([wayland], wayland), ([wayland, xorg], xorg)):
                with mock.patch.object(screen.notice, 'desktops', lambda found=found: found):
                    self.assertEqual(chosen, screen.find_desktop())
                    self.assertEqual('', screen.no_desktop())
        with mock.patch.multiple(screen, LINUX=False, MACOS=True, WINDOWS=False), mock.patch.object(screen.notice, 'desktops', lambda: []):
            self.assertEqual('', screen.no_desktop(), 'only Linux opens a terminal by itself')


@unittest.skipIf(sys.platform == 'win32', 'Wayland is for Linux')
class WaylandTest(unittest.TestCase):
    """The portal is a stand-in, but the messages to it go through a real socket."""

    def setUp(self):
        from spherealm.remote import dbus, wayland
        self.dbus, self.wayland = dbus, wayland
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.path = f'{folder.name}/bus'
        self.calls, self.code, self.granted = [], 0, 3
        listener = socket.socket(socket.AF_UNIX)
        self.addCleanup(listener.close)
        listener.bind(self.path)
        listener.listen()
        threading.Thread(target=self.serve, args=(listener,), daemon=True).start()
        for patch in (mock.patch.dict(os.environ, {'HOME': folder.name, 'DBUS_SESSION_BUS_ADDRESS': f'unix:path={self.path},guid=1'}),
                      mock.patch.object(wayland, 'GStreamer')):
            patch.start()
            self.addCleanup(patch.stop)

    def serve(self, listener):
        while True:
            try:
                self.client, _ = listener.accept()
            except OSError:
                return
            stream = self.client.makefile('rb')
            for answer in (b'OK 1\r\n', b'AGREE_UNIX_FD\r\n', b''):
                stream.readline()
                self.client.sendall(answer)
            while head := stream.read(16):
                size, serial, headers = struct.unpack_from('<III', head, 4)
                fields = dict(self.dbus.Reader(head + stream.read(headers + -headers % 8), '<', 12).read('a(yv)')[0])
                self.answer(serial, fields[3], self.dbus.Reader(stream.read(size)).read(fields.get(8, '')))

    def send(self, kind, signature='', *values, **headers):
        body = self.dbus.pack(signature, values)
        numbers = {name: number for number, name in self.dbus.HEADERS.items()}
        fields = [(numbers[name], value) for name, value in headers.items()] + ([(8, ('g', signature))] if signature else [])
        head = self.dbus.pack('yyyyuua(yv)', [ord('l'), kind, 0, 1, len(body), 1, fields])
        self.client.sendall(head + bytes(-len(head) % 8) + body)

    def answer(self, serial, method, values):
        if method not in ('Hello', 'AddMatch', 'Get'):
            self.calls.append((method, *values))
        if method.startswith('Notify'):
            return
        result = {'Hello': ('s', ':1.5'), 'AddMatch': (), 'Get': ('v', ('u', 2))}.get(method, ('o', f'/request/{method}'))
        if method in ('CreateSession', 'SelectDevices', 'SelectSources', 'Start'):
            results = {'CreateSession': {'session_handle': ('s', '/session')}, 'Start': {
                'devices': ('u', self.granted), 'restore_token': ('s', 'next'), 'streams': ('a(ua{sv})', [
                    (40, {'size': ('(ii)', (1000, 500)), 'position': ('(ii)', (0, 0))}), (41, {'size': ('(ii)', (800, 600))})])}}
            code = self.code if method == 'Start' else 0
            # Before the answer, as it may happen
            self.send(4, 'ua{sv}', code, {} if code else results.get(method, {}), path=('o', f'/request/{method}'), interface=('s', 'x'), member=('s', 'Response'))
        self.send(2, *result, reply=('u', serial))

    def wait(self, count):
        for _ in range(500):
            if len(self.calls) >= count:
                break
            time.sleep(0.01)
        return self.calls

    def test_values_are_the_same_after_writing_and_reading(self):
        signature, values = 'yba{sv}a(ii)xsas', [1, True, {'a': ('u', 5), 'b': ('(sd)', ('é', 1.5))}, [(1, -2)], -9, 'ő', []]
        read = self.dbus.Reader(bytes(self.dbus.pack(signature, values))).read(signature)
        self.assertEqual([1, True, {'a': 5, 'b': ('é', 1.5)}, [(1, -2)], -9, 'ő', []], read)

    def test_user_is_asked_and_the_token_is_kept_for_the_next_time(self):
        desktop = self.wayland.Desktop()
        self.assertEqual('', desktop.prepare())
        self.assertEqual(['CreateSession', 'SelectDevices', 'SelectSources', 'Start'], [call[0] for call in self.calls])
        self.assertNotIn('restore_token', self.calls[1][2])
        self.assertEqual(0o600, self.wayland.token_file().stat().st_mode & 0o777)
        self.calls.clear()
        desktop.bus.socket.close()  # the stand-in has one visitor at a time
        self.wayland.Desktop().prepare()
        self.assertEqual('next', self.calls[1][2]['restore_token'])
        self.assertNotIn('restore_token', self.calls[2][2], 'the portal refuses it there')

    def test_refusal_is_final(self):
        self.code = 1
        with self.assertRaisesRegex(helper.Final, 'did not allow'):
            self.wayland.Desktop().prepare()
        self.assertEqual('', self.wayland.read_token())

    def test_mouse_and_keys_go_to_the_right_display(self):
        desktop = self.wayland.Desktop()
        desktop.key('KeyA', 'a', True)  # nobody has allowed it yet
        desktop.prepare()
        self.calls.clear()
        second = desktop.displays()[1]
        self.assertEqual({'x': 1000, 'y': 0, 'width': 800, 'height': 600}, second)
        pressed = helper.Pressed(desktop)
        pressed.handle({'t': 'button', 'b': 2, 'down': True, 'x': 0.5, 'y': 0.5}, tuple(second.values()))
        pressed.handle({'t': 'wheel', 'dx': 0, 'dy': 2, 'x': 0.5, 'y': 0.5}, tuple(second.values()))
        pressed.handle({'t': 'type', 'text': 'a'}, None)
        self.assertEqual([
            ('NotifyPointerMotionAbsolute', '/session', {}, 41, 400.0, 300.0), ('NotifyPointerButton', '/session', {}, 0x111, 1),
            ('NotifyPointerAxisDiscrete', '/session', {}, 0, 2), ('NotifyKeyboardKeysym', '/session', {}, 97, 1), ('NotifyKeyboardKeysym', '/session', {}, 97, 0),
        ], self.wait(5))

    def test_looking_only_is_told_and_respected(self):
        self.granted = 0
        desktop = self.wayland.Desktop()
        self.wayland.save_token('old')
        self.assertIn('mouse and the keyboard', desktop.prepare())
        self.assertEqual('', self.wayland.read_token(), 'or the user could never allow more')
        self.calls.clear()
        desktop.button(0, True, 1, 1)
        desktop.type('a')
        time.sleep(0.05)
        self.assertEqual([], self.calls)

    def test_end_by_the_user_is_final(self):
        desktop = self.wayland.Desktop()
        desktop.prepare()
        self.send(4, 'a{sv}', {}, path=('o', '/session'), interface=('s', 'x'), member=('s', 'Closed'))
        with self.assertRaisesRegex(helper.Final, 'ended the sharing'):
            for _ in range(500):
                with mock.patch.object(desktop, '_open'), mock.patch.object(desktop, 'shown', (0, mock.Mock(problem=lambda: '', read=lambda: None))):
                    desktop.capture(desktop.displays()[0], None)
                time.sleep(0.01)


@unittest.skipIf(sys.platform == 'win32', 'terminals are for Unix')
class NoticeTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        for name, value in {'PUBLIC': Path(folder.name), 'NOTICE': Path(folder.name, 'notice.json'), 'LINUX': True}.items():
            patch = mock.patch.object(notice, name, value)
            patch.start()
            self.addCleanup(patch.stop)

    def test_terminals_are_told_once_and_again_about_somebody_new(self):
        told, lines = [], {'/dev/pts/1', '/dev/pts/2'}
        with mock.patch.object(notice, 'terminals', lambda: set(lines)), mock.patch.object(notice, 'desktops', list), \
                mock.patch.object(notice, 'echo', lambda line, text: told.append((line, text)) or True):
            it = notice.Notice()
            it.own = {'/dev/pts/2'}  # of the administrator
            self.assertEqual('terminal', it.update(['Ann'], 'Remote'))
            self.assertEqual('terminal', it.update(['Ann'], 'Remote'))
            lines.add('/dev/pts/3')  # logs in later
            it.update(['Ann'], 'Remote')
            self.assertEqual([('/dev/pts/1', 'Remote (Ann)'), ('/dev/pts/3', 'Remote (Ann)')], told)
            it.update(['Ann', 'Bob'], 'Remote')
            it.update(['Bob'], 'Remote')
            self.assertEqual(4, len(told))
            lines.clear()
            self.assertEqual('nobody', it.update(['Bob'], 'Remote'))

    def test_desktop_without_a_window_gets_a_notification_once(self):
        desktop = {'id': 'a', 'uid': 1000, 'variables': {'WAYLAND_DISPLAY': 'wayland-0'}}
        with mock.patch.multiple(notice, terminals=set, desktops=lambda: [desktop], start=mock.Mock(), is_running=lambda window: False), \
                mock.patch.object(notice.time, 'sleep'), mock.patch.object(notice, 'notify', return_value=True) as notify:
            it = notice.Notice()
            self.assertEqual(['shown', 'shown'], [it.update(['Ann'], 'Remote') for _ in range(2)])
            notify.assert_called_once()
            notify.return_value = False
            self.assertIn('did not open', notice.Notice().update(['Ann'], 'Remote'))

    def test_lists_of_who_and_systemd_are_read(self):
        answers = {'who': 'ann  pts/0  2026-12-21 10:00 (10.0.0.1)\nbob  :0  2026-12-21\nttyx  tty3  2026-12-21\n',
                   'loginctl': '  4 1000 ann -     pts/0\n  5 1001 eve seat0 tty2 active no -\n  6 1001 eve - - active no -\n'}
        with mock.patch.object(notice, 'run', lambda program, *_, **__: answers[program]):
            self.assertLessEqual({'/dev/pts/0', '/dev/tty3', '/dev/tty2'}, notice.terminals())

    def test_text_cannot_control_the_terminal(self):
        import tty
        master, slave = os.openpty()
        self.addCleanup(os.close, master)
        self.addCleanup(os.close, slave)
        tty.setraw(slave)
        self.assertTrue(notice.echo(os.ttyname(slave), 'Távoli\x1b[2J\n(Ann)'))
        self.assertEqual('\r\n\a\r\n*** Távoli [2J (Ann) ***\r\n\r\n', os.read(master, 1000).decode())


@unittest.skipIf(sys.platform == 'win32', 'terminals are for Unix')
class TerminalTest(unittest.TestCase):
    def open(self, program, scenario):
        """Run a scenario(terminal, wait_for) with a stand-in for login."""
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        Path(folder.name, 'login').write_text(f'#!/bin/sh\n{program}\n')
        Path(folder.name, 'login').chmod(0o755)

        async def main():
            got = []

            async def send(data):
                got.append(data)

            async def wait_for(text):
                for _ in range(500):
                    if text in b''.join(part[1:] for part in got):
                        return
                    await asyncio.sleep(0.01)
                self.fail(f'{text} is not in {got}')
            it = terminal.Terminal(send)
            it.start(100, 30)
            try:
                await scenario(it, wait_for)
            finally:
                await it.stop()
            return got

        command = lambda *arguments: [sys.executable, '-I', '-B', str(SOURCE / 'main.py'), *arguments]  # noqa: E731
        with mock.patch.object(terminal.notice, 'command', command), \
                mock.patch.object(terminal, 'environment', lambda: {'PATH': f"{folder.name}:{os.environ['PATH']}"}):
            return asyncio.run(main())

    def test_it_is_a_terminal_that_can_be_used(self):
        async def scenario(it, wait_for):
            await wait_for(b'30 100')
            it.input([{'t': 'size', 'cols': 90, 'rows': 20}, {'t': 'data', 'data': 'árvíz\r'}])
            await wait_for('got árvíz 20 90'.encode())
            await asyncio.wait_for(it.task, 10)

        got = self.open('stty size; : > /dev/tty || exit; read line; echo "got $line $(stty size)"', scenario)
        self.assertTrue(all(part[:1] == terminal.OUTPUT for part in got))
        self.assertEqual(terminal.OUTPUT, got[-1])  # the end

    def test_programs_end_with_it(self):
        pids = []

        async def scenario(it, wait_for):
            await wait_for(b'ready')
            pids.append(int(Path(self.pid).read_text()))

        with tempfile.TemporaryDirectory() as folder:
            self.pid = f'{folder}/pid'
            self.open(f'echo $$ > {self.pid}; echo ready; exec sleep 60', scenario)
        for _ in range(300):
            if not Path(f'/proc/{pids[0]}').exists() or ') Z' in Path(f'/proc/{pids[0]}/stat').read_text():
                return
            time.sleep(0.01)
        self.fail('It still runs')


class PowerShellTest(unittest.TestCase):
    def test_finding_nothing_is_not_a_failure(self):
        with mock.patch.object(shell, 'run', return_value='') as run:
            shell.powershell('Get-Process -Name nothing -ErrorAction SilentlyContinue')
        script = base64.b64decode(run.call_args.args[-1]).decode('utf-16-le')
        self.assertTrue(script.rstrip().endswith('\nexit 0'))

    def test_service_of_windows_is_started_stopped_and_removed(self):
        with mock.patch.multiple(service, LINUX=False, MACOS=False, WINDOWS=True), mock.patch.object(shell, 'run', return_value='') as run, \
                mock.patch('builtins.print'):
            service._start()
            service._stop()
            service.uninstall()
        given = [json.loads(call.kwargs['data']) for call in run.call_args_list]
        self.assertEqual(4, len(given))
        self.assertEqual({'task': service.TASK, 'script': str(service.BASE / 'run.ps1')}, given[0])


class FilesTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = folder.name

    def upload(self, name, content, **options):
        state = OPS['file.upload'](folder=self.folder, name=name, session='a', **options)
        if 'upload' in state:
            OPS['file.chunk'](upload=state['upload'], data=base64.b64encode(content).decode(), session='a')
            OPS['file.finish'](upload=state['upload'], session='a')
        return state

    def test_upload_read_rename_and_delete(self):
        content = os.urandom(files.CHUNK + 10)
        self.upload('é.bin', content)
        path = os.path.join(self.folder, 'é.bin')
        first = OPS['file.read'](path=path)
        second = OPS['file.read'](path=path, offset=files.CHUNK)
        self.assertEqual((False, True), (first['end'], second['end']))
        self.assertEqual(content, base64.b64decode(first['data']) + base64.b64decode(second['data']))

        self.assertEqual({'exists': True}, self.upload('é.bin', b'new'))
        os.chmod(path, 0o600)
        self.upload('é.bin', b'new', overwrite=True)
        self.assertEqual(b'new', Path(path).read_bytes())
        self.assertEqual(0o600, os.stat(path).st_mode & 0o777)

        OPS['file.folder'](folder=self.folder, name='sub')
        OPS['file.rename'](path=path, target=os.path.join(self.folder, 'sub', 'b.bin'))
        self.assertEqual(['sub'], [entry['name'] for entry in OPS['file.list'](path=self.folder)['entries']])
        OPS['file.delete'](paths=[os.path.join(self.folder, 'sub')])
        self.assertEqual([], os.listdir(self.folder))

    def test_upload_belongs_to_its_session_and_is_removed_with_it(self):
        state = OPS['file.upload'](folder=self.folder, name='a', session='a')
        with self.assertRaises(OpError):
            OPS['file.chunk'](upload=state['upload'], data='', session='b')
        files.forget('a')
        self.assertEqual([], os.listdir(self.folder))

    def test_wrong_names_are_refused(self):
        for name in ('..', '', 'a/b'):
            with self.assertRaises(OpError):
                OPS['file.upload'](folder=self.folder, name=name, session='a')

    def test_a_whole_drive_is_not_deleted(self):
        with mock.patch.object(files, 'shutil') as shutil, mock.patch.object(files.os, 'unlink') as unlink:
            shutil.Error = OSError
            for path in ('relative', os.path.abspath(os.sep)):
                with self.assertRaises(OpError):
                    OPS['file.delete'](paths=[path])
            shutil.rmtree.assert_not_called()
            unlink.assert_not_called()

    def test_deleting_a_link_keeps_its_target(self):
        target = os.path.join(self.folder, 'target')
        os.mkdir(target)
        os.symlink(target, os.path.join(self.folder, 'link'))
        OPS['file.delete'](paths=[os.path.join(self.folder, 'link')])
        self.assertEqual(['target'], os.listdir(self.folder))


class CertificatesTest(unittest.TestCase):
    def test_certificate_is_read_like_openssl_does(self):
        with tempfile.TemporaryDirectory() as folder:
            subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '30', '-subj', '/C=HU/O=Lab/CN=pc.lab.test',
                            '-keyout', f'{folder}/key', '-out', f'{folder}/pem'], check=True, capture_output=True)
            pem = Path(folder, 'pem').read_bytes()
            told = subprocess.run(['openssl', 'x509', '-in', f'{folder}/pem', '-noout', '-fingerprint', '-sha256', '-serial'],
                                  check=True, capture_output=True, text=True).stdout.replace(':', '')
        item = certificates.describe(certificates._certificates(pem)[0])
        self.assertEqual(('pc.lab.test', 'C=HU, O=Lab, CN=pc.lab.test'), (item['name'], item['subject']))
        self.assertIn(item['sha256'], told)
        self.assertIn(item['serial'].lstrip('0'), told)
        self.assertLess(item['from'], item['until'])
        self.assertEqual([], certificates._certificates(b'not a certificate'))


@unittest.skipIf(sys.platform == 'win32', 'signals are for Unix')
class OverviewTest(unittest.TestCase):
    def test_computer_is_described(self):
        info = OPS['system.info']()
        json.dumps(info)
        self.assertGreater(info['memory_total'], info['memory_used'])
        for part in ('hardware', 'software', 'security'):
            self.assertIsInstance(info[part], dict)

    @unittest.skipIf(paths.WINDOWS, 'One script reads everything there')
    def test_a_part_that_fails_leaves_the_others(self):
        def broken():
            raise ValueError('no such thing')

        with mock.patch.dict(details.UNIX, {'hardware': broken, 'battery': lambda: {'level': 50}}), self.assertLogs('spherealm', 'WARNING'):
            found = details.details()
        self.assertEqual({'level': 50}, found['battery'])
        self.assertIn('security', found)

    def test_placeholders_of_makers_are_left_out(self):
        for text in ('To Be Filled By O.E.M.', 'Default string', 'System Serial Number', '0000000', '', None):
            self.assertIsNone(details._real(text), text)
        self.assertEqual('OptiPlex 7010', details._real('OptiPlex 7010 '))

    def test_linux_connection_is_read(self):
        with mock.patch.object(details, '_out', return_value='default via 10.0.0.1 dev eth7 proto dhcp metric 100\n'), \
                mock.patch.object(details, '_read', side_effect=lambda path: 'nameserver 10.0.0.2' if str(path) == '/etc/resolv.conf' else ''):
            found = details._linux_connection()
        self.assertEqual(('eth7', '10.0.0.1', ['10.0.0.2'], None), tuple(found[key] for key in ('interface', 'gateway', 'dns', 'speed')))


class ProcessTest(unittest.TestCase):
    def test_process_is_listed_and_ended(self):
        process = subprocess.Popen(['sleep', '60'])
        self.addCleanup(process.kill)
        self.assertIn(process.pid, [row['pid'] for row in OPS['process.list']()])
        OPS['process.end'](pid=process.pid)
        self.assertNotEqual(0, process.wait(5))

    def test_the_system_and_the_agent_are_protected(self):
        with mock.patch.object(processes.os, 'kill') as kill:
            for pid in (0, 1, -1, os.getpid(), os.getppid()):
                with self.assertRaises(OpError):
                    OPS['process.end'](pid=pid)
            kill.assert_not_called()


class ApiTest(unittest.TestCase):
    def test_only_encrypted_addresses(self):
        for url in ('https://panel.lab.test', 'http://127.0.0.1:8000', 'wss://panel.lab.test/x'):
            api.require_tls(url)
        for url in ('http://panel.lab.test', 'ws://panel.lab.test', 'http://127.0.0.1.evil.test'):
            with self.assertRaises(api.ApiError):
                api.require_tls(url)


@unittest.skipIf(sys.platform == 'win32', 'run.sh is for Unix')
class KnownTest(unittest.TestCase):
    def test_panel_is_told_again_and_a_failure_does_not_end_the_connection(self):
        posts, waits = [], []

        def post(path, data):
            posts.append((path, data))
            if len(posts) == 1:
                raise api.ApiError('The panel cannot be reached')

        async def sleep(seconds):
            waits.append(seconds)
            if len(waits) == 3:
                raise asyncio.CancelledError

        me = agent.Agent.__new__(agent.Agent)
        me.api = mock.Mock(post=post)
        with mock.patch.dict(OPS, {'system.info': lambda: {'hostname': 'pc'}}), mock.patch.object(agent.asyncio, 'sleep', sleep), self.assertLogs('agent', 'WARNING'):
            with self.assertRaises(asyncio.CancelledError):
                asyncio.run(me.keep_known())
        self.assertEqual(posts, [('data', {'name': 'system.info', 'data': {'hostname': 'pc'}})] * 2)
        self.assertEqual(waits[1:], [agent.TELL_EVERY] * 2)


@unittest.skipIf(sys.platform == 'win32', 'sh is for Unix')
class PowerTest(unittest.TestCase):
    """Nothing is turned off: the programs are only looked at."""

    def test_command_of_every_system(self):
        for name, start, stop in (('LINUX', 'reboot', 'poweroff'), ('MACOS', '-r', '-h'), ('WINDOWS', '/r', '/s')):
            systems = {**dict.fromkeys(('LINUX', 'MACOS', 'WINDOWS'), False), name: True}
            with mock.patch.multiple(system, **systems), mock.patch.object(system, 'run') as run, mock.patch.object(system, 'launch') as launch:
                for action, word in (('restart', start), ('shutdown', stop)):
                    system.power(action)
                    self.assertIn(word, (launch if name == 'MACOS' else run).call_args.args)
                with self.assertRaises(OpError):
                    system.power('explode')
                self.assertEqual(2, run.call_count + launch.call_count)

    def test_program_that_goes_on_in_the_background_is_not_waited_for(self):
        started = time.monotonic()
        shell.launch('/bin/sh', '-c', '(sleep 4; exec true "$0") &', '-r')
        self.assertLess(time.monotonic() - started, 2)
        with self.assertRaisesRegex(OpError, 'NOT super-user'):
            shell.launch('/bin/sh', '-c', 'echo NOT super-user >&2; exit 1')


class TellingTest(unittest.TestCase):
    def test_user_is_only_told_about_files_screen_and_terminal(self):
        async def scenario():
            with mock.patch.object(agent, 'load_config', dict), mock.patch.object(agent, 'Api'):
                me = agent.Agent()
            sent, people = [], []

            async def send(**message):
                sent.append(message)

            async def start_screen(session):
                self.assertEqual(['Ann'], people[-1])  # before the screen is shown
                me.screens[session] = mock.AsyncMock()
                return {}
            me.send, me.start_screen = send, start_screen
            me.notice.update = lambda names, text: people.append(names) or ('shown' if names else '')

            async def ask(op, session='a'):
                await me.answer({'s': session, 'id': 1, 'op': op})
                self.assertTrue(sent[-1]['ok'], sent[-1])

            quiet = {name: lambda **_: None for name in ('system.info', 'process.list', 'file.list')}
            with mock.patch.dict(OPS, quiet):
                await me.begin_session({'s': 'a', 'user': 'Ann', 'kind': 'management', 'n': 1})
                self.assertEqual({'t': 'opened', 's': 'a', 'notice': ''}, sent[-1])
                await ask('system.info')
                await ask('process.list')
                self.assertEqual([], people)

                await ask('screen.start')
                self.assertEqual('shown', sent[-2]['notice'])
                await ask('screen.stop')
                self.assertEqual([], people[-1])
                self.assertEqual({'t': 'notice', 's': 'a', 'notice': ''}, sent[-2])

                await ask('file.list')
                count = len(people)
                await ask('file.list')
                self.assertEqual((['Ann'], count), (people[-1], len(people)))

                await me.begin_session({'s': 'b', 'user': 'Bob', 'kind': 'desktop', 'n': 2})
                self.assertEqual(['Ann', 'Bob'], people[-1])
                await me.end_session('a')
                self.assertEqual(['Bob'], people[-1])
                await me.end_session('b')
                self.assertEqual([], people[-1])
        asyncio.run(scenario())


class UpdateTest(unittest.TestCase):
    """The real run.sh with small stand-ins for the agent and its Python, in a temporary folder."""

    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.base = Path(folder.name)
        (self.base / 'data').mkdir()
        (self.base / 'run.sh').write_text((SOURCE / 'install/run.sh').read_text())
        self.place('versions/1', self.agent('print("one")'))
        self.place('runtimes/3', self.python())
        (self.base / 'current').write_text('1 3\n')
        for name, value in {
            'BASE': self.base,
            'python_path': lambda version: self.base / 'runtimes' / version / 'python/bin/python3',
            'read_versions': self.versions,
        }.items():
            patch = mock.patch.object(update, name, value)
            patch.start()
            self.addCleanup(patch.stop)

    def versions(self, name='current'):
        path = self.base / name
        return tuple(path.read_text().split()) if path.exists() else (None, None)

    @staticmethod
    def agent(code):
        return {'main.py': (f'import sys\nif sys.argv[1] == "check": sys.exit()\n{code}', 0o644),
                'install/run.sh': ((SOURCE / 'install/run.sh').read_text(), 0o644)}

    @staticmethod
    def python():
        return {'python/bin/python3': (f'#!/bin/sh\nexec "{sys.executable}" "$@"\n', 0o755)}

    def place(self, folder, content):
        for name, (text, mode) in content.items():
            path = self.base / folder / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(text)
            path.chmod(mode)

    def start(self):
        return subprocess.run(['sh', str(self.base / 'run.sh')], capture_output=True, text=True)

    def update_to(self, version, code):
        archives = {'agent': self.agent(code), 'python': self.python()}

        def download(path, target, sha256):
            with tarfile.open(target, 'w:gz') as tar:
                for name, (text, mode) in archives[path].items():
                    info = tarfile.TarInfo(name)
                    info.size, info.mode = len(text.encode()), mode
                    tar.addfile(info, io.BytesIO(text.encode()))

        offer = {kind: {'version': number, 'path': kind, 'sha256': ''} for kind, number in (('agent', version), ('python', '4'))}
        return update.apply(mock.Mock(download=download), offer)

    def test_failed_update_goes_back(self):
        self.assertTrue(self.update_to('2', 'sys.exit("broken")'))
        self.assertEqual(('2', '4'), self.versions())
        self.assertIn('broken', self.start().stderr)
        self.assertEqual(('1', '3'), self.versions())
        self.assertFalse(update.is_trying())
        self.assertEqual('one\n', self.start().stdout)
        self.assertFalse(self.update_to('2', ''), 'It is not tried again at once')

    def test_confirmed_update_stays(self):
        self.update_to('2', 'print("two")')
        update.confirm()
        self.assertEqual('two\n', self.start().stdout)
        self.assertEqual(('2', '4'), self.versions())

        self.update_to('3', '')
        update.confirm()
        self.assertEqual({'2', '3'}, {path.name for path in (self.base / 'versions').iterdir()})

    def test_old_version_makes_place_for_the_new_one(self):
        # The running agent prepares the update and exits, while run.sh waits for it.
        self.place('versions/1', self.agent(
            f'from pathlib import Path\nb = Path({json.dumps(str(self.base))})\n'
            '(b/"previous").write_text("1 3\\n"); (b/"trying").write_text(""); (b/"current").write_text("2 3\\n")'))
        self.start()
        self.assertEqual(('2', '3'), self.versions())
        self.assertTrue(update.is_trying())


@unittest.skipUnless(sys.platform == 'darwin', 'Only macOS lists programs by the name of their file')
class ProgramNameTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.base = Path(folder.name).resolve()
        self.bin = self.base / 'runtimes/3/python/bin'
        self.bin.mkdir(parents=True)
        (self.bin / 'python3.14').write_text('#!/bin/sh\necho works\n')
        (self.bin / 'python3.14').chmod(0o755)
        (self.bin / 'python3').symlink_to('python3.14')

    def test_the_file_gets_the_name_of_the_agent_once(self):
        with mock.patch.object(paths, 'BASE', self.base):
            self.assertTrue(paths.name_program(str(self.bin / 'python3')))
            self.assertFalse(paths.name_program(str(self.bin / 'python3')))
        self.assertEqual('SpheRealmAgent', (self.bin / 'python3').resolve().name)
        self.assertEqual({'SpheRealmAgent', 'python3', 'python3.14'}, {path.name for path in self.bin.iterdir()})
        self.assertEqual('works\n', subprocess.run([str(self.bin / 'python3')], capture_output=True, text=True).stdout)

    def test_a_python_that_is_not_of_the_agent_is_left_alone(self):
        with mock.patch.object(paths, 'BASE', self.base / 'other'):
            self.assertFalse(paths.name_program(str(self.bin / 'python3')))
        self.assertFalse((self.bin / 'python3.14').is_symlink())


if __name__ == '__main__':
    unittest.main()
