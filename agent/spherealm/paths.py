"""Where things are on the disk.

BASE/current             "AGENT_VERSION PYTHON_VERSION", read by run.sh and run.ps1
BASE/previous, trying, failed    see update.py
BASE/versions/AGENT_VERSION/     this program
BASE/runtimes/PYTHON_VERSION/    its own Python
BASE/data/               configuration and log, only for administrators
BASE/public/             what the notice shows, readable for everybody
"""
import json
import os
import shutil
import sys
from pathlib import Path

WINDOWS = sys.platform == 'win32'
MACOS = sys.platform == 'darwin'
LINUX = sys.platform.startswith('linux')

VERSION_DIR = Path(__file__).resolve().parents[1]
BASE = VERSION_DIR.parents[1]
DATA = BASE / 'data'
PUBLIC = BASE / 'public'
CONFIG = DATA / 'config.json'
NOTICE = PUBLIC / 'notice.json'
PROGRAM = 'SpheRealmAgent'  # what macOS calls the agent in Privacy & Security


def python_path(version: str) -> Path:
    home = BASE / 'runtimes' / version / 'python'
    return home / 'python.exe' if WINDOWS else home / 'bin' / 'python3'


def name_program(executable: str = sys.executable) -> bool:
    """macOS lists a program by the name of its file, which would be python3.14. The file gets the
    name of the agent, and its old name becomes a link. True: it was changed just now."""
    program = Path(executable).resolve()
    if not MACOS or program.name == PROGRAM or (BASE / 'runtimes').resolve() not in program.parents:
        return False
    # A copy, then each name in one step: whenever this is interrupted, Python still starts.
    target, temporary = program.with_name(PROGRAM), program.with_name(PROGRAM + '.new')
    temporary.unlink(missing_ok=True)
    shutil.copy2(program, temporary)
    os.replace(temporary, target)
    temporary.symlink_to(PROGRAM)
    os.replace(temporary, program)
    return True


def write(path: Path, text: str, mode: int = 0o644) -> None:
    """Replace a file in one step, so nobody reads half of it."""
    temporary = path.with_name(path.name + '.new')
    descriptor = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode)
    with os.fdopen(descriptor, 'w', encoding='utf-8', newline='\n') as file:
        file.write(text)
    if not WINDOWS:
        os.chmod(temporary, mode)
    os.replace(temporary, path)


def read_versions(name: str = 'current') -> tuple:
    """(agent version, Python version) of one of the state files."""
    try:
        agent, python = (BASE / name).read_text(encoding='utf-8').split()
        return agent, python
    except (OSError, ValueError):
        return None, None


def load_config() -> dict:
    return json.loads(CONFIG.read_text(encoding='utf-8'))


def save_config(config: dict) -> None:
    write(CONFIG, json.dumps(config, indent=1), 0o600)
