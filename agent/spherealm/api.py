"""Requests to the panel over HTTPS.

The agent proves who it is with a JWT that it signs for every request with its own secret. The
secret itself is only sent once, by the panel, when the computer is enrolled.
"""
import base64
import email.utils
import hashlib
import hmac
import json
import os
import ssl
import time
import urllib.error
import urllib.request
import uuid
from pathlib import Path
from urllib.parse import urlsplit

CA_FILES = ('/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/ca-bundle.pem', '/etc/ssl/cert.pem')


class ApiError(Exception):
    def __init__(self, message: str, status: int = 0):
        super().__init__(message)
        self.status = status


def require_tls(url: str) -> None:
    """Everything is encrypted. Only a test on the same computer may go without."""
    parts = urlsplit(url)
    if parts.scheme not in ('https', 'wss') and parts.hostname not in ('127.0.0.1', '::1', 'localhost'):
        raise ApiError(f'The address has to be encrypted (https): {url}')


def tls(ca: str = None) -> ssl.SSLContext:
    context = ssl.create_default_context()
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    for path in CA_FILES:  # this Python does not know where the distribution keeps them
        if os.path.exists(path):
            context.load_verify_locations(path)
            break
    if ca:
        context.load_verify_locations(cadata=ca)
    return context


def _encode(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b'=').decode()


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *_):
        return None


class Api:
    def __init__(self, config: dict):
        self.config = config
        self.skew = 0  # seconds this clock is behind the panel
        require_tls(config['server'])

    def token(self) -> str:
        now = int(time.time() + self.skew)
        head = _encode(json.dumps({'alg': 'HS256', 'typ': 'JWT', 'kid': self.config['agent']}).encode())
        body = _encode(json.dumps({'aud': 'spherealm', 'iat': now, 'exp': now + 60, 'jti': uuid.uuid4().hex}).encode())
        signature = hmac.new(self.config['secret'].encode(), f'{head}.{body}'.encode(), hashlib.sha256).digest()
        return f'{head}.{body}.{_encode(signature)}'

    def _open(self, path: str, data: dict = None, signed: bool = True, timeout: float = 30):
        for attempt in (1, 2):
            request = urllib.request.Request(f"{self.config['server'].rstrip('/')}/api/agent/{path}", method='GET' if data is None else 'POST')
            request.add_header('Accept', 'application/json')
            request.add_header('User-Agent', 'SpheRealm-Agent')
            if signed:
                request.add_header('Authorization', f'Bearer {self.token()}')
            if data is not None:
                request.add_header('Content-Type', 'application/json')
                request.data = json.dumps(data).encode()
            opener = urllib.request.build_opener(urllib.request.HTTPSHandler(context=tls(self.config.get('ca'))), _NoRedirect)
            try:
                return opener.open(request, timeout=timeout)
            except urllib.error.HTTPError as error:
                with error:
                    body = error.read(10000)
                    date = email.utils.parsedate_to_datetime(error.headers['Date']).timestamp() if error.headers.get('Date') else None
                if signed and attempt == 1 and error.code == 401 and date and abs(date - time.time() - self.skew) > 20:
                    self.skew = date - time.time()  # the clock of this computer is wrong
                    continue
                try:
                    message = json.loads(body)['message']
                except (ValueError, KeyError, TypeError):
                    message = f'HTTP {error.code}'
                raise ApiError(message, error.code) from None
            except (OSError, ValueError) as error:
                raise ApiError(f'The panel cannot be reached: {getattr(error, "reason", error)}') from None

    def post(self, path: str, data: dict, signed: bool = True) -> dict:
        with self._open(path, data, signed) as response:
            try:
                return json.loads(response.read())
            except ValueError:
                raise ApiError(f"{self.config['server']} answers, but it is not the panel.") from None

    def download(self, path: str, target: Path, sha256: str) -> None:
        digest = hashlib.sha256()
        with self._open(path, timeout=120) as response, open(target, 'wb') as file:
            while data := response.read(1024 * 256):
                digest.update(data)
                file.write(data)
        if not hmac.compare_digest(digest.hexdigest(), sha256):
            target.unlink()
            raise ApiError('The downloaded file is damaged.')
