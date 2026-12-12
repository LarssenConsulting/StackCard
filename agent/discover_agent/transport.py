"""HTTPS client for the central API.

Certificate verification is always on and cannot be turned off. Optionally the
server public key is pinned: the SHA-256 of its SubjectPublicKeyInfo, base64,
the same value as:
  openssl x509 -in cert.pem -pubkey -noout | openssl pkey -pubin -outform der \
    | openssl dgst -sha256 -binary | base64
"""

import base64
import errno
import hashlib
import http.client
import json
import socket
import ssl
import time
from urllib.parse import urlsplit

from discover_agent import __version__, trace

DEFAULT_TIMEOUT = 30
# Bounds the TCP connection to each address; the call's own timeout then covers the TLS handshake and the
# exchange. Without it a filtered address held the whole 300 s inventory timeout before the next was tried.
CONNECT_TIMEOUT = 15

_ERRNO_TEXT = {
    errno.ECONNREFUSED: "connexion refusée",
    errno.ENETUNREACH: "réseau injoignable",
    errno.EHOSTUNREACH: "hôte injoignable",
    errno.ETIMEDOUT: f"délai dépassé ({CONNECT_TIMEOUT} s)",
}


class PinMismatch(ssl.SSLError):
    """The server presented a valid certificate whose public key is not the pinned one."""


class CentralUnreachable(OSError):
    """No address of the central accepted a connection; the message names each address and why."""


def _endpoint(sockaddr):
    host, port = sockaddr[0], sockaddr[1]
    return f"[{host}]:{port}" if ":" in host else f"{host}:{port}"


def _why(exc):
    if isinstance(exc, (TimeoutError, socket.timeout)):
        return f"délai dépassé ({CONNECT_TIMEOUT} s)"
    return _ERRNO_TEXT.get(getattr(exc, "errno", None)) or getattr(exc, "strerror", None) or str(exc)


def connect_any(host, port, timeout, resolver=None, connector=None):
    """Connect to the first address of `host` that answers, giving each one CONNECT_TIMEOUT.

    The connected socket gets `timeout` back. When every address fails, CentralUnreachable lists them all,
    so a filtered IPv4 is not hidden behind the error of the last (often IPv6) address tried.
    """
    resolver = resolver or socket.getaddrinfo
    connector = connector or socket.create_connection
    try:
        infos = resolver(host, port, 0, socket.SOCK_STREAM)
    except OSError as exc:
        reason = getattr(exc, "strerror", None) or str(exc)
        trace.emit(f"résolution DNS de {host} : échec ({reason})")
        raise CentralUnreachable(f"Central injoignable : résolution DNS de {host} impossible ({reason})") from exc
    addresses = []
    for info in infos:
        if info[4] not in addresses:
            addresses.append(info[4])
    trace.emit(f"résolution DNS de {host} : " + ", ".join(address[0] for address in addresses))
    failures = []
    for address in addresses:
        started = time.monotonic()
        try:
            sock = connector(address[:2], CONNECT_TIMEOUT)
        except OSError as exc:
            failures.append(f"{_endpoint(address)} {_why(exc)}")
            trace.emit(f"connexion à {_endpoint(address)} : {_why(exc)} ({time.monotonic() - started:.1f} s)")
            continue
        trace.emit(f"connexion à {_endpoint(address)} : établie ({time.monotonic() - started:.1f} s)")
        sock.settimeout(timeout)
        return sock
    raise CentralUnreachable("Central injoignable : " + " ; ".join(failures))


def _tlv(data, pos):
    """Read one DER element at `pos`: return (tag, value_start, value_end)."""
    tag, first = data[pos], data[pos + 1]
    if first < 0x80:
        return tag, pos + 2, pos + 2 + first
    size = first & 0x7F
    length = int.from_bytes(data[pos + 2:pos + 2 + size], "big")
    start = pos + 2 + size
    return tag, start, start + length


def spki_from_certificate(der):
    _, cert_start, _ = _tlv(der, 0)          # Certificate
    _, pos, _ = _tlv(der, cert_start)         # tbsCertificate
    tag, _, end = _tlv(der, pos)
    if tag == 0xA0:                           # optional explicit version
        pos = end
    for _ in range(5):                        # serial, signature, issuer, validity, subject
        _, _, pos = _tlv(der, pos)
    _, _, end = _tlv(der, pos)
    return der[pos:end]


def spki_sha256(der):
    return base64.b64encode(hashlib.sha256(spki_from_certificate(der)).digest()).decode()


def _normalize_pin(pin):
    return pin.strip().removeprefix("sha256/")


def _context(ca_file):
    context = ssl.create_default_context(cafile=ca_file)
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    return context


def post_json(url, payload, token=None, ca_file=None, pin_sha256=None, timeout=DEFAULT_TIMEOUT):
    parts = urlsplit(url)
    if parts.scheme != "https":
        raise ValueError(f"refusing non-HTTPS URL: {url}")
    connection = http.client.HTTPSConnection(
        parts.hostname, parts.port or 443, context=_context(ca_file), timeout=timeout
    )
    # Each address gets CONNECT_TIMEOUT, then the socket gets `timeout` back (see connect_any).
    connection._create_connection = lambda address, *rest: connect_any(address[0], address[1], timeout)
    try:
        connection.connect()
        if pin_sha256:
            presented = spki_sha256(connection.sock.getpeercert(binary_form=True))
            if presented != _normalize_pin(pin_sha256):
                raise PinMismatch(f"server key {presented} does not match the pinned key")
        headers = {
            "Content-Type": "application/json",
            "Accept": "application/json",
            "User-Agent": f"discover-agent/{__version__}",
        }
        if token:
            headers["Authorization"] = f"Bearer {token}"
        path = (parts.path or "/") + (f"?{parts.query}" if parts.query else "")
        # Compact UTF-8, the encoding the section caps are measured in.
        body = json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode("utf-8", "replace")
        started = time.monotonic()
        trace.emit(f"envoi de {len(body) / 1048576:.2f} Mio à {parts.hostname}…")
        connection.request("POST", path, body=body, headers=headers)
        response = connection.getresponse()
        raw = response.read()
        trace.emit(f"réponse HTTP {response.status} en {time.monotonic() - started:.1f} s")
        try:
            body = json.loads(raw) if raw else {}
        except ValueError:
            body = {"raw": raw[:500].decode("utf-8", errors="replace")}
        return response.status, body
    finally:
        connection.close()
