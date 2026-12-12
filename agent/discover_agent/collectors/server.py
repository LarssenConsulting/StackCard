"""Server identity: names, addresses, OS and virtualization."""

import ipaddress
import json
import platform
import socket

from discover_agent import util


def parse_ip_addr(json_str):
    interfaces = []
    for iface in json.loads(json_str):
        if iface.get("ifname") == "lo":
            continue
        addresses = [
            f"{a['local']}/{a['prefixlen']}"
            for a in iface.get("addr_info", [])
            if a.get("scope") != "link"
        ]
        interfaces.append({"name": iface["ifname"], "addresses": addresses})
    return interfaces


def parse_route_get(json_str):
    routes = json.loads(json_str)
    return routes[0].get("prefsrc") if routes else None


def parse_route_get_v6(json_str):
    """The IPv6 source address the kernel would use to go out, if it is a global one; else None."""
    routes = json.loads(json_str)
    prefsrc = routes[0].get("prefsrc") if routes else None
    try:
        address = ipaddress.IPv6Address(prefsrc or "")
    except ValueError:  # IPv4, a zone (%eth0), or nothing
        return None
    return None if address.is_link_local or address.is_loopback else str(address)


def parse_os_release(text):
    for line in text.splitlines():
        if line.startswith("PRETTY_NAME="):
            return line.split("=", 1)[1].strip().strip('"')
    return None


def _safe(fn, default=None):
    try:
        return fn()
    except (util.CommandError, ValueError, IndexError, KeyError):
        return default


def collect_server(runner=util.run, reader=util.read_text):
    os_release = reader("/etc/os-release") or ""
    return {
        "hostname": socket.gethostname(),
        "fqdn": socket.getfqdn(),
        "machine_id": (reader("/etc/machine-id") or "").strip() or None,
        "primary_ip": _safe(lambda: parse_route_get(runner(["ip", "-j", "route", "get", "1.1.1.1"]))),
        # Agent 0.10: no IPv6 route (or only link-local) gives None, and nothing else changes.
        "primary_ipv6": _safe(lambda: parse_route_get_v6(runner(["ip", "-j", "-6", "route", "get", "2001:4860:4860::8888"]))),
        "os": parse_os_release(os_release),
        "kernel": platform.release(),
        # systemd-detect-virt exits 1 and prints "none" on bare metal.
        "virtualization": _safe(lambda: runner(["systemd-detect-virt"]).strip(), "none"),
        "interfaces": _safe(lambda: parse_ip_addr(runner(["ip", "-j", "addr"])), []),
    }
