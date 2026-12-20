"""Tests of the agent. Run with: python3 -m unittest discover -s tests/agent

They only touch temporary folders and processes of their own. Where a protection is tested, the
function that would do the harm is replaced, so a broken protection cannot do any.
"""
import base64
import io
import json
import os
import subprocess
import sys
import tarfile
import tempfile
import unittest
from pathlib import Path
from unittest import mock

SOURCE = Path(__file__).resolve().parents[2] / 'agent'
sys.dont_write_bytecode = True
sys.path.insert(0, str(SOURCE))

from spherealm import api, update  # noqa: E402
from spherealm.ops import OPS, certificates, files, processes  # noqa: E402
from spherealm.shell import OpError  # noqa: E402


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


if __name__ == '__main__':
    unittest.main()
