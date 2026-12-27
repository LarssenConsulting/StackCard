"""Section `apache`: loaded modules, vhosts, a few allow-listed directives and, since 0.11, the config files.

`directives`: only `*.conf` files are scanned (not `.load` files, `envvars`...), only the directives of
`defaults.APACHE_DIRECTIVES` leave, as file, line and value. Everything under /etc/apache2 is scanned,
including `*-available`; `enabled` tells whether Apache loads the file.

`files` (0.11): every file Apache loads, in load order, as `apache2ctl -t -D DUMP_INCLUDES` lists it (files
included from outside /etc/apache2 too), except `.load` files, so the central can show it and have it reviewed.
Each one is read as a file anyone may control (`util.read_regular_file`), capped (FILE_LIMIT each, TOTAL_LIMIT
in all: past them, the path and size only), and masked: `redact_config` (secret-looking environment variables,
credential headers, LDAP and DBD passwords), then `redact`. Best effort, like every free text the agent sends.
"""

import os
import re

from discover_agent import util
from discover_agent.collectors import apache as ctl
from discover_agent.redact import MASK, is_secret_name, redact
from discover_agent.sections.core import Collected, describe, read_source
from discover_agent.sections.defaults import APACHE_DIRECTIVES
from discover_agent.sections.tools import run_tool

APACHE_ROOT = "/etc/apache2"
DUMP_INCLUDES = ["apache2ctl", "-t", "-D", "DUMP_INCLUDES"]
FILE_LIMIT = 256 * 1024
TOTAL_LIMIT = 2 * 1024 * 1024

_DUMP_LINE = re.compile(r"^\s*\((?:\*|\d+)\)\s+(/\S.*?)\s*$")
# Apache joins a line ending with a backslash to the next one: so does the masking, or a value on the next line escapes it.
_CONTINUATION = re.compile(r"\\\r?\n[ \t]*")
_SETENV = re.compile(r"^(\s*(?:SetEnv|Define)\s+)(\S+)(\s+)\S.*$", re.IGNORECASE)
_SETENVIF = re.compile(r"^\s*(?:SetEnvIf|SetEnvIfNoCase|SetEnvIfExpr|BrowserMatch|BrowserMatchNoCase)\s", re.IGNORECASE)
_ASSIGNMENT = re.compile(r"(?<![\w-])([!\w.-]+=)(\"[^\"]*\"|'[^']*'|\S+)")
_REWRITE_ENV = re.compile(r"(\b(?:E|env)=)([\w.-]+)(:)([^,\]]+)", re.IGNORECASE)
_HEADER = re.compile(
    r"^(\s*(?:Request)?Header\s+(?:always\s+|onsuccess\s+)?(?:set|append|add|setifempty|merge)\s+)(\S+)(\s+)\S.*$",
    re.IGNORECASE,
)
_SECRET_HEADERS = frozenset({"authorization", "proxy-authorization", "cookie", "set-cookie", "x-api-key", "x-auth-token"})
# Directives whose whole argument is a secret: the known ones, and any named …Password, …Passphrase or …Secret
# (OIDCClientSecret, OIDCCryptoPassphrase, AuthDBDUserPassword…). SSLPassPhraseDialog names a program, not a secret.
_WHOLE_VALUE = re.compile(
    r"^(\s*(?:AuthLDAPBindPassword|DBDParams|\w*(?:Password|Passphrase|Secret))\s+)\S.*$", re.IGNORECASE
)
_CANONICAL = {name.lower(): name for name in APACHE_DIRECTIVES}


def walk_files(root, onerror=None):
    """Every file and symlink below `root`, sorted; links to directories are not followed."""
    found = []
    for base, dirs, names in os.walk(root, followlinks=False, onerror=onerror):
        dirs.sort()
        found += [os.path.join(base, n) for n in names]
        found += [os.path.join(base, d) for d in dirs if os.path.islink(os.path.join(base, d))]
    return sorted(found)


def _section_of(path):
    """('sites', True) for sites-available/x.conf; ('sites', False) for sites-enabled; else None."""
    parts = path[len(APACHE_ROOT) + 1:].split("/")
    if len(parts) < 2:
        return None
    for suffix, available in (("-available", True), ("-enabled", False)):
        if parts[0].endswith(suffix):
            return parts[0][: -len(suffix)], available
    return None


def parse_directives(text):
    """(line, directive, value) for the allow-listed directives; comments are skipped."""
    found = []
    for number, line in ctl._logical_lines(text):
        if not line or line.startswith("#") or line.startswith("<"):
            continue
        parts = line.split(None, 1)
        name = _CANONICAL.get(parts[0].lower())
        if name:
            found.append((number, name, parts[1].strip() if len(parts) > 1 else ""))
    return found


_CTL_S_LINE = re.compile(
    r"(?:port (?P<port>\d+) namevhost|^\S*:(?P<port2>\d+))\s+(?P<name>\S+)\s+\((?P<file>/[^():]+):(?P<line>\d+)\)"
)


def parse_dump_includes(output):
    """The paths `apache2ctl -t -D DUMP_INCLUDES` lists, in load order."""
    return [m.group(1) for m in map(_DUMP_LINE.match, output.splitlines()) if m]


def _secret_name(name):
    """The same rule as `redact` (so PWD and AUTH count as words of the name), quotes around the name ignored."""
    return is_secret_name(name.strip("\"'").rstrip("=:"))


def _secret_header(name):
    """A credential header, named as mod_headers reads it: quotes and a trailing colon ignored, any case."""
    name = name.strip("\"'").rstrip(":").lower()
    return name in _SECRET_HEADERS or _secret_name(name)


def redact_config(text):
    """Mask what an Apache config holds as a secret, line by line, then the general `redact` pass."""
    lines = []
    for line in _CONTINUATION.sub(" ", text).split("\n"):
        line = _REWRITE_ENV.sub(lambda e: e.group(1) + e.group(2) + e.group(3) + MASK if _secret_name(e.group(2)) else e.group(0), line)
        if (m := _SETENV.match(line)) and _secret_name(m.group(2)):
            line = m.group(1) + m.group(2) + m.group(3) + MASK
        elif _SETENVIF.match(line):
            line = _ASSIGNMENT.sub(lambda a: a.group(1) + MASK if _secret_name(a.group(1)) else a.group(0), line)
        elif (m := _HEADER.match(line)) and _secret_header(m.group(2)):
            line = m.group(1) + m.group(2) + m.group(3) + MASK
        elif m := _WHOLE_VALUE.match(line):
            line = m.group(1) + MASK
        lines.append(line)
    return redact("\n".join(lines))


def _files(runner, reader, errors):
    output = read_source(errors, " ".join(DUMP_INCLUDES), lambda: run_tool(runner, DUMP_INCLUDES))
    if output is None:
        return None
    files, total = [], 0
    for order, path in enumerate(p for p in parse_dump_includes(output) if not p.endswith(".load")):
        entry = {"path": path, "order": order, "size": None, "content": None, "too_large": False}
        text = reader(path)
        if text is None:
            errors[f"read {path}"] = "unreadable"
        else:
            entry["size"] = len(text.encode())
            if entry["size"] > FILE_LIMIT or total + entry["size"] > TOTAL_LIMIT:
                entry["too_large"] = True
            else:
                entry["content"] = redact_config(text)
                total += entry["size"]
        files.append(entry)
    return files


def _ctl_s_entries(output):
    """(file, line) -> (name, port) as `apache2ctl -S` prints them; the fallback for unparsed blocks."""
    found = {}
    for raw in output.splitlines():
        match = _CTL_S_LINE.search(raw.strip())
        if match:
            key = (match.group("file"), int(match.group("line")))
            found.setdefault(key, (match.group("name"), int(match.group("port") or match.group("port2"))))
    return found


def _vhosts(output, reader, errors):
    parsed, vhosts = {}, []
    printed = _ctl_s_entries(output)
    for path, line in ctl.parse_ctl_s(output):
        if path not in parsed:
            text = reader(path)
            if text is None:
                errors[f"read {path}"] = "unreadable"
            parsed[path] = dict(ctl.parse_vhosts_text(text or ""))
        block = parsed[path].get(line)
        if block is not None:
            vhosts.append({"server_name": block["server_name"], "port": block["port"], "file": path, "line": line})
        elif (path, line) in printed:  # no matching <VirtualHost> in the file: keep what -S says
            name, port = printed[(path, line)]
            vhosts.append({"server_name": name, "port": port, "file": path, "line": line})
    for macro in ctl.parse_ctl_s_macros(output):
        vhosts.append({"server_name": macro["server_name"], "port": macro["port"],
                       "file": macro["config_file"], "line": None})
    return sorted(vhosts, key=lambda v: (v["server_name"] or "", v["port"] or 0, v["file"], v["line"] or 0))


def _emit(result, path, text, enabled):
    for number, name, value in parse_directives(text):
        result.append({"file": path, "line": number, "directive": name,
                       "value": redact(value), "enabled": enabled})


def _directives(reader, walker, islink, resolve, read_target, errors):
    def onerror(exc):
        errors[f"walk {getattr(exc, 'filename', None) or APACHE_ROOT}"] = describe(exc)

    files = [p for p in walker(APACHE_ROOT, onerror) if p.endswith(".conf")]
    known = set(files)
    enabled_targets, outside = set(), set()
    for path in files:
        kind = _section_of(path)
        if kind and not kind[1] and islink(path):
            target = resolve(path)
            enabled_targets.add(target)
            if target not in known:
                outside.add(target)
    result = []
    for path in files:
        kind = _section_of(path)
        if kind and not kind[1] and islink(path):
            continue  # the target is read on its own, once
        text = reader(path)
        if text is None:
            errors[f"read {path}"] = "unreadable"
            continue
        _emit(result, path, text, not (kind and kind[1]) or resolve(path) in enabled_targets)
    for target in sorted(outside):
        # What Apache loads through a link that leaves /etc/apache2; the owner may be anyone.
        text = read_target(target)
        if text is None:
            errors[f"read {target}"] = "unreadable or dangling link target"
            continue
        _emit(result, target, text, True)
    return sorted(result, key=lambda d: (d["file"], d["line"], d["directive"]))


def collect(runner=util.run, reader=util.read_regular_file, walker=walk_files, islink=os.path.islink,
            resolve=os.path.realpath, read_target=util.read_regular_file):
    errors = {}
    # apache2ctl absent: NotInstalled for the whole section.
    modules_text = None
    try:
        modules_text = run_tool(runner, ["apache2ctl", "-M"])
    except util.NotInstalled:
        raise
    except Exception as exc:
        errors["apache2ctl -M"] = describe(exc)
    modules = None if modules_text is None else sorted(ctl.parse_ctl_m(modules_text))

    vhosts = None
    output = read_source(errors, "apache2ctl -S", lambda: run_tool(runner, ["apache2ctl", "-S"]))
    if output is not None:
        vhosts = _vhosts(output, reader, errors)
    directives = _directives(reader, walker, islink, resolve, read_target, errors)
    files = _files(runner, reader, errors)
    return Collected({"modules": modules, "vhosts": vhosts, "directives": directives, "files": files}, errors)
