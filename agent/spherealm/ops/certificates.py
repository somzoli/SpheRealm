"""Certificates the computer trusts or uses."""
import base64
import glob
import hashlib
import os
import re
import ssl
import tempfile
from datetime import datetime, timezone

from ..paths import LINUX, MACOS, WINDOWS
from ..shell import OpError, as_list, powershell, run

PEM = re.compile(r'-----BEGIN (?:TRUSTED )?CERTIFICATE-----.+?-----END (?:TRUSTED )?CERTIFICATE-----', re.S)
NAMES = {'2.5.4.3': 'CN', '2.5.4.6': 'C', '2.5.4.7': 'L', '2.5.4.8': 'ST', '2.5.4.10': 'O', '2.5.4.11': 'OU',
         '0.9.2342.19200300.100.1.25': 'DC', '1.2.840.113549.1.9.1': 'E'}

KEYCHAIN = '/Library/Keychains/System.keychain'
ROOTS = '/System/Library/Keychains/SystemRootCertificates.keychain'
# Folder for own certificates, command that applies them, file with everything that is trusted.
LINUX_TRUST = [
    ('/usr/local/share/ca-certificates', ('update-ca-certificates',), '/etc/ssl/certs/ca-certificates.crt'),
    ('/etc/pki/ca-trust/source/anchors', ('update-ca-trust', 'extract'), '/etc/pki/tls/certs/ca-bundle.crt'),
    ('/etc/pki/trust/anchors', ('update-ca-certificates',), '/etc/ssl/ca-bundle.pem'),
    ('/etc/ca-certificates/trust-source/anchors', ('update-ca-trust',), '/etc/ssl/certs/ca-certificates.crt'),
]


# ------------------------------------------------------------- Reading a certificate

def _items(data: bytes) -> list:
    """Content of a DER sequence: (tag, value, value with its header)."""
    result, at = [], 0
    while at < len(data):
        start, tag, length = at, data[at], data[at + 1]
        at += 2
        if length & 0x80:
            size = length & 0x7F
            length = int.from_bytes(data[at:at + size], 'big')
            at += size
        result.append((tag, data[at:at + length], data[start:at + length]))
        at += length
    return result


def _oid(data: bytes) -> str:
    parts, value = [min(data[0] // 40, 2)], 0
    parts.append(data[0] - parts[0] * 40)
    for byte in data[1:]:
        value = value << 7 | byte & 0x7F
        if not byte & 0x80:
            parts.append(value)
            value = 0
    return '.'.join(map(str, parts))


def _dn(data: bytes) -> str:
    parts = []
    for _, group, _ in _items(data):
        for _, pair, _ in _items(group):
            (_, oid, _), (tag, value, _) = _items(pair)[:2]
            name = _oid(oid)
            parts.append(f'{NAMES.get(name, name)}={value.decode("utf-16-be" if tag == 0x1E else "utf-8", "replace")}')
    return ', '.join(parts)


def _time(tag: int, value: bytes) -> str:
    text = value.decode()
    if tag == 0x17:  # two digits for the year
        text = ('19' if int(text[:2]) >= 50 else '20') + text
    return datetime.strptime(text[:14], '%Y%m%d%H%M%S').replace(tzinfo=timezone.utc).isoformat()


def describe(der: bytes) -> dict:
    fields = _items(_items(_items(der)[0][1])[0][1])
    if fields[0][0] == 0xA0:  # version
        fields = fields[1:]
    serial, _, issuer, validity, subject = (field[1] for field in fields[:5])
    start, end = _items(validity)[:2]
    subject, issuer = _dn(subject), _dn(issuer)
    common = re.search(r'(?:^|, )CN=([^,]+)', subject)
    return {
        'id': hashlib.sha1(der).hexdigest().upper(), 'name': common.group(1) if common else subject, 'subject': subject, 'issuer': issuer,
        'serial': serial.hex().upper(), 'from': _time(*start[:2]), 'until': _time(*end[:2]),
        'sha256': hashlib.sha256(der).hexdigest().upper(), 'pem': ssl.DER_cert_to_PEM_cert(der),
    }


def _describe_all(certificates) -> list:
    result = {}
    for der in certificates:
        try:
            item = describe(der)
        except (IndexError, ValueError):
            continue
        result.setdefault(item['id'], item)
    return sorted(result.values(), key=lambda item: item['name'].lower())


def _from_pem(text: str) -> list:
    return [ssl.PEM_cert_to_DER_cert(block.replace('TRUSTED ', '')) for block in PEM.findall(text)]


# ---------------------------------------------------------------------- Operations

def _linux() -> tuple:
    for folder, command, bundle in LINUX_TRUST:
        if os.path.isdir(folder):
            return folder, command, bundle
    raise OpError('The certificate store of this Linux distribution is not known.')


def stores() -> list:
    if WINDOWS:
        return [{'id': name, 'label': label, 'editable': True} for name, label in (
            ('My', 'Personal'), ('Root', 'Trusted root authorities'), ('CA', 'Intermediate authorities'),
            ('TrustedPeople', 'Trusted people'), ('TrustedPublisher', 'Trusted publishers'))]
    own = 'System keychain' if MACOS else 'Added on this computer'
    return [{'id': 'own', 'label': own, 'editable': True}, {'id': 'system', 'label': 'Trusted by the system', 'editable': False}]


def listing(store: str) -> list:
    if WINDOWS:
        _known(store)
        found = as_list(powershell('ConvertTo-Json -Compress @(Get-ChildItem "Cert:\\LocalMachine\\$($in.store)" | ForEach-Object { @{ der = [Convert]::ToBase64String($_.RawData); key = $_.HasPrivateKey } })', store=store))
        keys = {hashlib.sha1(base64.b64decode(item['der'])).hexdigest().upper() for item in found if item['key']}
        return [{**item, 'key': item['id'] in keys} for item in _describe_all(base64.b64decode(item['der']) for item in found)]
    if MACOS:
        return _describe_all(_from_pem(run('security', 'find-certificate', '-a', '-p', ROOTS if store == 'system' else KEYCHAIN)))
    folder, _, bundle = _linux()
    ders = []
    for path in [bundle] if store == 'system' else _files(folder):
        with open(path, 'rb') as file:
            ders += _certificates(file.read())
    return _describe_all(ders)


def _files(folder: str) -> list:
    return [path for path in glob.glob(f'{glob.escape(folder)}/**/*', recursive=True) if os.path.isfile(path)]


def _certificates(data: bytes) -> list:
    """PEM (any number of them) or DER."""
    if b'-----BEGIN' in data:
        return _from_pem(data.decode('utf-8', 'replace'))
    try:
        describe(data)
        return [data]
    except (IndexError, ValueError):
        return []


def _known(store: str) -> None:
    if not any(item['id'] == store and item['editable'] for item in stores()):
        raise OpError('This store cannot be changed.')


def add(store: str, data: str, password: str = None, trust: bool = True) -> dict:
    """A certificate, or on Windows and Mac a PFX/P12 file with its key."""
    _known(store)
    raw = base64.b64decode(data)
    ders = _certificates(raw)
    if not ders and (LINUX or password is None):
        raise OpError('This is not a certificate.' if LINUX else 'This is not a certificate. A PFX file needs its password.')
    if WINDOWS:
        if ders:
            powershell('''$s = New-Object System.Security.Cryptography.X509Certificates.X509Store $in.store, 'LocalMachine'
$s.Open('ReadWrite'); try { foreach ($c in $in.certificates) { $s.Add((New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 (,[Convert]::FromBase64String($c)))) } } finally { $s.Close() }''',
                       store=store, certificates=[base64.b64encode(der).decode() for der in ders])
        else:
            powershell('''$flags = [System.Security.Cryptography.X509Certificates.X509KeyStorageFlags]'MachineKeySet, PersistKeySet'
$c = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 ([Convert]::FromBase64String($in.data)), $in.password, $flags
$s = New-Object System.Security.Cryptography.X509Certificates.X509Store $in.store, 'LocalMachine'
$s.Open('ReadWrite'); try { $s.Add($c) } finally { $s.Close() }''', store=store, data=data, password=password)
        return {'added': len(ders) or 1}
    if MACOS:
        with tempfile.TemporaryDirectory() as folder:
            if not ders:
                path = os.path.join(folder, 'import.p12')
                with open(path, 'wb') as file:
                    file.write(raw)
                run('security', 'import', path, '-k', KEYCHAIN, '-f', 'pkcs12', '-P', password)
            for number, der in enumerate(ders):
                path = os.path.join(folder, f'{number}.cer')
                with open(path, 'wb') as file:
                    file.write(der)
                if trust:
                    run('security', 'add-trusted-cert', '-d', '-r', 'trustRoot', '-k', KEYCHAIN, path)
                else:
                    run('security', 'import', path, '-k', KEYCHAIN, '-t', 'cert')
        return {'added': len(ders) or 1}
    folder, command, _ = _linux()
    for der in ders:
        with open(os.path.join(folder, f'spherealm-{describe(der)["id"][:16].lower()}.crt'), 'w', encoding='ascii') as file:
            file.write(ssl.DER_cert_to_PEM_cert(der))
    run(*command)
    return {'added': len(ders)}


def delete(store: str, id: str) -> None:
    _known(store)
    if not re.fullmatch('[0-9A-F]{40}', id):
        raise OpError('Unknown certificate.')
    if WINDOWS:
        powershell('Remove-Item "Cert:\\LocalMachine\\$($in.store)\\$($in.id)"', store=store, id=id)
    elif MACOS:
        run('security', 'delete-certificate', '-Z', id, '-t', KEYCHAIN)
    else:
        folder, command, _ = _linux()
        for path in _files(folder):
            with open(path, 'rb') as file:
                found = [describe(der)['id'] for der in _certificates(file.read())]
            if id in found:
                if len(found) > 1:
                    raise OpError(f'{path} contains other certificates too, change it in the file manager.')
                os.unlink(path)
                run(*command)
                return
        raise OpError('The certificate does not exist any more.')


OPS = {'certificate.stores': stores, 'certificate.list': listing, 'certificate.add': add, 'certificate.delete': delete}
