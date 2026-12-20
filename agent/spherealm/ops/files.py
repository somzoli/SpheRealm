"""File manager. Uploads are written next to their place and renamed when they are complete."""
import base64
import os
import shutil
import stat
import tempfile
import uuid

from ..paths import WINDOWS
from ..shell import OpError

CHUNK = 256 * 1024
_uploads = {}  # id => (session, file, temporary path, final path)


def _path(path: str) -> str:
    if not isinstance(path, str) or not os.path.isabs(path) or '\0' in path:
        raise OpError('An absolute path is needed.')
    return os.path.normpath(path)


def _name(name: str) -> str:
    if not name or name in ('.', '..') or any(sign in name for sign in ('/', '\0') + (tuple('\\:*?"<>|') if WINDOWS else ())):
        raise OpError('This name cannot be used.')
    return name


def _explain(function):
    def wrapped(**args):
        try:
            return function(**args)
        except (OSError, shutil.Error) as error:
            raise OpError(f'{getattr(error, "strerror", None) or error}: {getattr(error, "filename", "") or ""}'.rstrip(': ')) from None
    return wrapped


def _owner(info) -> str:
    if WINDOWS:
        return ''
    import pwd
    try:
        return pwd.getpwuid(info.st_uid).pw_name
    except KeyError:
        return str(info.st_uid)


def roots() -> list:
    if WINDOWS:
        return [f'{letter}:\\' for letter in 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' if os.path.exists(f'{letter}:\\')]
    return ['/']


def listing(path: str = '') -> dict:
    path = _path(path or roots()[0])
    entries = []
    with os.scandir(path) as items:
        for item in items:
            try:
                info = item.stat(follow_symlinks=False)
                folder = item.is_dir()
            except OSError:
                continue
            entries.append({
                'name': item.name, 'path': item.path, 'folder': folder, 'link': item.is_symlink(),
                'size': None if folder else info.st_size, 'modified': int(info.st_mtime),
                'mode': stat.filemode(info.st_mode), 'owner': _owner(info),
            })
    parent = os.path.dirname(path)
    return {'path': path, 'parent': None if parent == path else parent, 'roots': roots(), 'entries': entries}


def read(path: str, offset: int = 0) -> dict:
    path = _path(path)
    if not stat.S_ISREG(os.stat(path).st_mode):
        raise OpError('Only files can be downloaded.')
    with open(path, 'rb') as file:
        size = os.fstat(file.fileno()).st_size
        file.seek(int(offset))
        data = file.read(CHUNK)
    return {'size': size, 'data': base64.b64encode(data).decode(), 'end': len(data) < CHUNK}


def upload(folder: str, name: str, overwrite: bool = False, session: str = '') -> dict:
    target = os.path.join(_path(folder), _name(name))
    if os.path.isdir(target):
        raise OpError('There is a folder with this name.')
    if os.path.exists(target) and not overwrite:
        return {'exists': True}
    # mkstemp never follows something that a user of the computer prepared here.
    descriptor, temporary = tempfile.mkstemp(prefix='.upload-', dir=os.path.dirname(target))
    number = uuid.uuid4().hex
    _uploads[number] = (session, os.fdopen(descriptor, 'wb'), temporary, target)
    return {'upload': number, 'chunk': CHUNK}


def _upload(number: str, session: str) -> tuple:
    if number not in _uploads or _uploads[number][0] != session:
        raise OpError('The upload was interrupted.')
    return _uploads[number]


def chunk(upload: str, data: str, session: str = '') -> None:
    _upload(upload, session)[1].write(base64.b64decode(data))


def finish(upload: str, session: str = '') -> None:
    _, file, temporary, target = _upload(upload, session)
    del _uploads[upload]
    try:
        with file:
            if not WINDOWS:
                # Belongs to whom the replaced file or the folder belongs, not to the agent.
                like = os.stat(target) if os.path.exists(target) else None
                owner = like or os.stat(os.path.dirname(target))
                os.fchmod(file.fileno(), stat.S_IMODE(like.st_mode) & 0o777 if like else 0o644)
                if os.geteuid() == 0:
                    os.fchown(file.fileno(), owner.st_uid, owner.st_gid)
        if WINDOWS:
            # A file made by mkstemp is private; a copy gets the permissions of the folder.
            shutil.copyfile(temporary, target)
            os.unlink(temporary)
        else:
            os.replace(temporary, target)
    except BaseException:
        if os.path.exists(temporary):
            os.unlink(temporary)
        raise


def cancel(upload: str, session: str = '') -> None:
    _, file, temporary, _ = _upload(upload, session)
    del _uploads[upload]
    file.close()
    os.unlink(temporary)


def forget(session: str) -> None:
    """The session is over: remove what it did not finish."""
    for number in [number for number, entry in list(_uploads.items()) if entry[0] == session]:
        try:
            cancel(number, session)
        except (OSError, OpError):
            pass


def make_folder(folder: str, name: str) -> None:
    parent = _path(folder)
    target = os.path.join(parent, _name(name))
    os.mkdir(target)
    if not WINDOWS and os.geteuid() == 0:
        info = os.stat(parent)
        os.chown(target, info.st_uid, info.st_gid, follow_symlinks=False)


def rename(path: str, target: str) -> None:
    """Also moves: the target is a name, or a whole path."""
    path = _path(path)
    target = _path(target) if os.path.isabs(target) else os.path.join(os.path.dirname(path), _name(target))
    if os.path.lexists(target) and not (os.path.exists(path) and os.path.samefile(path, target)):
        raise OpError('The target already exists.')
    shutil.move(path, target)


def delete(paths: list) -> None:
    paths = [_path(path) for path in paths]
    if any(os.path.dirname(path) == path or os.path.ismount(path) for path in paths):
        raise OpError('A whole drive cannot be deleted.')
    for path in paths:
        if os.path.isdir(path) and not os.path.islink(path):
            shutil.rmtree(path)
        else:
            os.unlink(path)


OPS = {f'file.{name}': _explain(function) for name, function in {
    'list': listing, 'read': read, 'upload': upload, 'chunk': chunk, 'finish': finish, 'cancel': cancel,
    'folder': make_folder, 'rename': rename, 'delete': delete,
}.items()}
# These get the session as an argument, so nobody can touch the upload of somebody else.
NEEDS_SESSION = ('file.upload', 'file.chunk', 'file.finish', 'file.cancel')
