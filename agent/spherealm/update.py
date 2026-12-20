"""Updating the agent and its Python, with a way back.

The new version is unpacked next to the old one, then `current` is changed, and the agent exits:
the service starts the new one. Until that has connected to the panel the file `trying` exists.
If the new one exits while `trying` is there, run.sh or run.ps1 goes back to `previous` and writes the
version that does not work into `failed`.
"""
import logging
import os
import shutil
import subprocess
import tarfile
import time
from pathlib import Path

from .api import Api, ApiError
from .paths import BASE, WINDOWS, python_path, read_versions, write
from .shell import FLAGS

log = logging.getLogger('update')
FAILED_FOR = 24 * 3600  # seconds until a version that failed is tried again


def is_trying() -> bool:
    return (BASE / 'trying').exists()


def failed() -> str:
    """"AGENT PYTHON" that did not work lately."""
    path = BASE / 'failed'
    try:
        if time.time() - path.stat().st_mtime < FAILED_FOR:
            return ' '.join(path.read_text(encoding='utf-8').split())
    except OSError:
        pass
    return ''


def unpack(archive: Path, target: Path) -> None:
    """All or nothing: a folder that exists is complete."""
    temporary = target.with_name(target.name + '.new')
    shutil.rmtree(temporary, ignore_errors=True)
    temporary.mkdir(parents=True)
    with tarfile.open(archive) as tar:
        if hasattr(tarfile, 'data_filter'):
            tar.extractall(temporary, filter='tar')
        else:
            tar.extractall(temporary)
    shutil.rmtree(target, ignore_errors=True)
    os.replace(temporary, target)


def apply(api: Api, offer: dict) -> bool:
    """Prepare the offered version. True: the agent has to be started again."""
    current = read_versions()
    wanted = (offer['agent']['version'], offer['python']['version'])
    if wanted == current or ' '.join(wanted) == failed():
        return False
    places = {'agent': BASE / 'versions' / wanted[0], 'python': BASE / 'runtimes' / wanted[1]}
    for kind, place in places.items():
        if not place.exists():
            log.info('Getting %s %s', kind, offer[kind]['version'])
            archive = BASE / 'data' / f'{kind}.download'
            try:
                api.download(offer[kind]['path'], archive, offer[kind]['sha256'])
                unpack(archive, place)
            finally:
                archive.unlink(missing_ok=True)
    result = subprocess.run([str(python_path(wanted[1])), '-I', '-B', str(places['agent'] / 'main.py'), 'check'],
                            stdin=subprocess.DEVNULL, capture_output=True, timeout=60, **FLAGS)
    if result.returncode:
        write(BASE / 'failed', ' '.join(wanted))
        raise ApiError(f'The new version does not start: {result.stderr.decode("utf-8", "replace")[-500:]}')
    write(BASE / 'previous', ' '.join(current) + '\n')
    write(BASE / 'trying', '')
    write(BASE / 'current', ' '.join(wanted) + '\n')
    log.info('Changing to %s with Python %s', *wanted)
    return True


def confirm() -> None:
    """This version works: forget the way back, except for the version before this one."""
    (BASE / 'trying').unlink(missing_ok=True)
    if not (BASE / 'current').exists():
        return
    install_runner()
    keep = {read_versions('current'), read_versions('previous')}
    for folder, position in (('versions', 0), ('runtimes', 1)):
        for place in (BASE / folder).glob('*'):
            if place.name not in {versions[position] for versions in keep}:
                shutil.rmtree(place, ignore_errors=True)


def install_runner() -> None:
    """The script of the service comes with the agent, so it is updated too."""
    name = 'run.ps1' if WINDOWS else 'run.sh'
    text = (Path(__file__).resolve().parents[1] / 'install' / name).read_text(encoding='utf-8')
    target = BASE / name
    if not target.exists() or target.read_text(encoding='utf-8') != text:
        write(target, text, 0o755)
