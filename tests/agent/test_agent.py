"""Tests of the agent. Run with: python3 -m unittest discover -s tests/agent

They only touch temporary folders and processes of their own. Where a protection is tested, the
function that would do the harm is replaced, so a broken protection cannot do any.
"""
import asyncio
import base64
import io
import json
import os
import subprocess
import sys
import struct
import tarfile
import tempfile
import threading
import unittest
import zlib
from pathlib import Path
from unittest import mock

SOURCE = Path(__file__).resolve().parents[2] / 'agent'
sys.dont_write_bytecode = True
sys.path.insert(0, str(SOURCE))

from spherealm import api, paths, screen, service, shell, update  # noqa: E402
from spherealm.ops import OPS, certificates, files, processes  # noqa: E402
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
            with mock.patch.object(screen, 'find_desktop', lambda: {}), mock.patch.object(screen, 'Helper', Helper):
                view.start(display=0, quality='fast')
                for _ in range(500):
                    if view.writer is None:
                        await asyncio.sleep(0.01)
                view.input([{'t': 'ack'}])
                await asyncio.wait_for(view.task, 10)
            return got

        self.assertEqual([b'\x01ab', b'\x00{"error": "No screen"}'], asyncio.run(scenario()))
        self.assertEqual([b'[{"t": "ack"}]'], sent)

    def test_desktop_without_a_way_to_show_it_is_told(self):
        wayland = {'id': 'a', 'uid': 1000, 'variables': {'DISPLAY': ':0', 'WAYLAND_DISPLAY': 'wayland-0'}}
        with mock.patch.multiple(screen, LINUX=True, MACOS=False, WINDOWS=False):
            for found, text in (([wayland], 'Wayland'), ([], 'Terminal')):
                with mock.patch.object(screen.notice, 'desktops', lambda found=found: found), self.assertRaisesRegex(OpError, text):
                    screen.find_desktop()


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
