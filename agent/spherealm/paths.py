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


def python_path(version: str) -> Path:
    home = BASE / 'runtimes' / version / 'python'
    return home / 'python.exe' if WINDOWS else home / 'bin' / 'python3'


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
