"""Section `ssh` (agent 0.8): OpenSSH server version, effective crypto settings and host keys.

- `version`, `build`, `openssl`: `/usr/sbin/sshd -V` (OpenSSH ≥ 9.6 prints its version; older ones
  print it with their usage, exit 1), e.g. `9.6p1`, `Ubuntu-3ubuntu13.5`, `OpenSSL 3.0.13 30 Jan 2024`.
- `config`: `/usr/sbin/sshd -T`, the effective global configuration (Match blocks not applied), keys of
  `defaults.SSHD_KEYS` only, each a list of values in sshd's order; the algorithm lists are split on commas.
- `host_keys`: for each `hostkey` of the configuration, the public half `<path>.pub` only:
  `{path, type, bits, fingerprint}`. The private key is never opened, the comment never leaves.

No sshd binary means the section is `not_installed` (a server without openssh-server).
sshd runs from its absolute system path, with `cwd=/` and a clean environment; it only reads its config.
"""

import os
import re

from discover_agent import util
from discover_agent.sections.core import Collected, read_source
from discover_agent.sections.defaults import SSHD_KEYS, SSHD_LIST_KEYS
from discover_agent.sections.persistence import _decode_key, _fingerprint

SSHD = "/usr/sbin/sshd"
CLEAN_ENV = {"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL": "C"}

_VERSION = re.compile(
    # The crypto library is whatever follows the comma (OpenSSL on Ubuntu, LibreSSL elsewhere).
    r"OpenSSH_(\d+\.\d+(?:p\d+)?)(?:[ \t]+([^,\r\n]+?))?(?:,[ \t]*([^\r\n]*?))?[ \t]*$", re.MULTILINE
)
_KEY_LINE = re.compile(
    r"(ssh-rsa|ssh-dss|ssh-ed25519|ecdsa-sha2-nistp(\d+)|sk-ssh-ed25519@openssh\.com"
    r"|sk-ecdsa-sha2-nistp(\d+)@openssh\.com)[ \t]+(\S+)"
)


def parse_version(text):
    match = _VERSION.search(text)
    if match is None:
        raise util.CollectorError(f"no OpenSSH version in sshd -V output: {text.strip()[:200]}")
    return {"version": match.group(1), "build": match.group(2), "openssl": match.group(3)}


def read_version(run_full):
    # `-V` is an option since OpenSSH 9.6; older sshd reject it and print the version with their usage.
    _code, out, err = run_full([SSHD, "-V"], cwd="/", env=dict(CLEAN_ENV))
    return parse_version(f"{err}\n{out}")


def parse_config(text):
    config = {}
    for line in text.splitlines():
        key, _, value = line.strip().partition(" ")
        key = key.lower()
        if key not in SSHD_KEYS:
            continue
        value = value.strip()
        values = [v for v in value.split(",") if v] if key in SSHD_LIST_KEYS else [value]
        config.setdefault(key, []).extend(values)
    if not config:
        raise util.CollectorError("unexpected sshd -T output: no known setting")
    return config


def read_config(run_full):
    code, out, err = run_full([SSHD, "-T"], cwd="/", env=dict(CLEAN_ENV))
    if code != 0:
        raise util.CollectorError(f"sshd -T exited {code}: {err.strip()[:500]}")
    return parse_config(out)


def _read_string(blob, pos):
    if pos + 4 > len(blob):
        raise ValueError("truncated key")
    size = int.from_bytes(blob[pos:pos + 4], "big")
    pos += 4
    if pos + size > len(blob):
        raise ValueError("truncated key")
    return blob[pos:pos + size], pos + size


def key_bits(key_type, blob, curve=None):
    """Size of the key: modulus of RSA, p of DSA, the curve otherwise."""
    if key_type in ("ssh-ed25519", "sk-ssh-ed25519@openssh.com"):
        return 256
    if curve:
        return int(curve)
    try:
        _, pos = _read_string(blob, 0)  # key type
        if key_type == "ssh-rsa":
            _, pos = _read_string(blob, pos)  # e
        number, _ = _read_string(blob, pos)  # n for RSA, p for DSA
    except ValueError:
        return None
    return int.from_bytes(number, "big").bit_length()


def parse_public_key(text):
    """(type, bits, fingerprint) of the first key line of a `.pub` file, None if there is none."""
    for line in text.splitlines():
        match = _KEY_LINE.match(line.strip())
        if match is None:
            continue
        key_type = match.group(1)
        blob = _decode_key(key_type, match.group(4))
        if blob is None:
            return None
        return key_type, key_bits(key_type, blob, match.group(2) or match.group(3)), _fingerprint(blob)
    return None


def _read_pub(pub, reader, exists):
    text = reader(pub)
    if text is None:
        raise util.CollectorError(f"unreadable: {pub}" if exists(pub) else f"missing: {pub}")
    return text


def read_host_keys(errors, paths, reader, exists):
    rows = []
    for path in paths:
        pub = f"{path}.pub"
        text = read_source(errors, f"host_key:{path}", lambda: _read_pub(pub, reader, exists))
        if text is None:
            continue
        parsed = parse_public_key(text)
        if parsed is None:
            errors[f"host_key:{path}"] = f"no public key in {pub}"
            continue
        key_type, bits, fingerprint = parsed
        rows.append({"path": path, "type": key_type, "bits": bits, "fingerprint": fingerprint})
    rows.sort(key=lambda r: r["path"])
    return rows


def collect(run_full=util.run_full, reader=util.read_regular_file, exists=os.path.exists):
    if not exists(SSHD):
        raise util.NotInstalled("openssh-server")
    errors = {}
    version = read_source(errors, "version", lambda: read_version(run_full)) or {}
    config = read_source(errors, "config", lambda: read_config(run_full))
    host_keys = None if config is None else read_host_keys(errors, config.get("hostkey", []), reader, exists)
    data = {
        "version": version.get("version"),
        "build": version.get("build"),
        "openssl": version.get("openssl"),
        "config": config,
        "host_keys": host_keys,
    }
    return Collected(data, errors)
