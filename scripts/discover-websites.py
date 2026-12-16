#!/usr/bin/env python3
"""Collect local routes. Run without arguments for a preview, or pass a root-only
JSON file with the machine's HTTPS report endpoint and signing key to publish.
"""

import base64
import hashlib
import hmac
import http.client
import ipaddress
import json
import os
import re
import shutil
import socket
import ssl
import struct
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from html import unescape
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import unquote_to_bytes, urljoin, urlsplit

HTTP_PORTS = {
    "cpa-manager-plus": "18317/tcp",
    "cli-proxy-api": "8317/tcp",
    "komari": "25774/tcp",
}

MAX_ICON = 65536
MAX_PNG = 2 * 1024 * 1024


class IconLinks(HTMLParser):
    def __init__(self):
        super().__init__()
        self.links = []

    def handle_starttag(self, tag, attrs):
        if tag == "link":
            fields = dict(attrs)
            rel = (fields.get("rel") or "").lower().split()
            if "icon" in rel or "apple-touch-icon" in rel:
                self.links.append(fields.get("href") or "")


def thumbnail(data):
    # Some apps advertise a full-size app icon. Use the system PNG decoder
    # where available, keeping the same small report even for a large source.
    width, height = struct.unpack(">II", data[16:24])
    if max(width, height) > 1024 or len(data) > MAX_PNG or not Path("/usr/bin/convert").is_file():
        return None
    try:
        return subprocess.check_output(
            ["/usr/bin/convert", "-limit", "thread", "1", "-limit", "disk", "0",
             "png:-[0]", "-thumbnail", "48x48>", "-strip", "png:-"],
            input=data, stderr=subprocess.DEVNULL, timeout=2,
        )
    except (OSError, subprocess.SubprocessError):
        return None


def icon_bytes(data):
    if len(data) > MAX_ICON and data.startswith(b"\x89PNG\r\n\x1a\n"):
        data = thumbnail(data)
        if not data:
            return None
    if data.startswith(b"\0\0\1\0") and len(data) > 32768:
        # Keep one complete frame near the rendered size, including its ICO directory.
        count = int.from_bytes(data[4:6], "little")
        entries = [data[i:i+16] for i in range(6, 6 + min(count, 64) * 16, 16)]
        for entry in sorted(entries, key=lambda e: abs((e[0] or 256) - 48)):
            size, offset = struct.unpack("<II", entry[8:])
            if not size or offset < 6 + count * 16 or offset + size > len(data):
                continue
            frame = data[offset:offset + size]
            if frame.startswith(b"\x89PNG\r\n\x1a\n") and size <= MAX_ICON:
                data = frame
                break
            if size + 22 <= 32768:
                data = b"\0\0\1\0\1\0" + entry[:12] + struct.pack("<I", 22) + frame
                break
    if not data or len(data) > MAX_ICON:
        return None
    if data.startswith(b"\0\0\1\0") and len(data) > 32768:
        return None
    raster = data.startswith((b"\0\0\1\0", b"\x89PNG", b"\xff\xd8", b"GIF8", b"RIFF"))
    if raster or data.lstrip().startswith((b"<svg", b"<?xml")):
        return base64.b64encode(data).decode("ascii")
    return None


def local_icon(url, api, deadline, route=None):
    origin = urlsplit(url)

    def read(path, *, image=False):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise TimeoutError
        client = http.client.HTTPSConnection if origin.scheme == "https" else http.client.HTTPConnection
        conn = client(origin.hostname, origin.port, timeout=min(remaining, 2))
        try:
            conn.request("GET", path, headers={"Accept-Encoding": "identity"})
            response = conn.getresponse()
            if response.status == 200:
                limit = 262144 if image else 131072
                if image and (response.getheader("Content-Type") or "").split(";")[0] == "image/png":
                    limit = MAX_PNG + 1
                return response.read(limit), None
            return b"", response.getheader("Location") if 300 <= response.status < 400 else None
        finally:
            conn.close()

    def same_origin(base, href):
        target = urlsplit(urljoin(base, href))
        if (target.scheme, target.netloc) == (origin.scheme, origin.netloc):
            return target.path + ("?" + target.query if target.query else "")
        return None

    def read_icon(path):
        for _ in range(3):
            data, location = read(path, image=True)
            if not location:
                return icon_bytes(data)
            path = same_origin(urljoin(url, path), location)
            if not path:
                break
        return None

    icon = read_icon("/favicon.ico") if origin.path in ("", "/") else None
    if icon and (route is None or "port" not in route):
        return icon
    path = "/management.html" if api else origin.path or "/"
    for _ in range(3):
        page, location = read(path)
        if not location:
            break
        path = same_origin(urljoin(url, path), location)
        if not path:
            return icon
    html = page.decode("utf-8", errors="replace")
    if route is not None and "port" in route:
        title = re.search(r"<title>\s*([^<]{1,200})</title>", html, re.I)
        if title and title[1].strip():
            route["title"] = " ".join(unescape(title[1]).split())[:80]
        if icon:
            return icon
    parser = IconLinks()
    parser.feed(html)
    for href in list(dict.fromkeys(parser.links))[:4]:
        if href.startswith("data:image/"):
            meta, _, value = href.partition(",")
            raw = base64.b64decode(value, validate=True) if meta.endswith(";base64") else unquote_to_bytes(value)
            icon = icon_bytes(raw)
        else:
            src = same_origin(urljoin(url, path), href)
            if not src or (src == "/favicon.ico" and origin.path in ("", "/")):
                continue
            icon = read_icon(src)
            if not icon and path != "/" and not path.endswith("/") and not href.startswith("/"):
                nested = same_origin(urljoin(url, path + "/"), href)
                if nested and nested != src:
                    icon = read_icon(nested)
        if icon:
            return icon
    return None


def attach_icons(routes, apps):
    # Remote tunnel hostnames use the panel's public fetcher. Rotate local
    # requests so a slow service cannot starve the remaining sites every run.
    local = [route for route in routes if route["via"] in ("docker", "tailscale")]
    if not local:
        return
    start = int(time.time() // 300) % len(local)
    api = {
        app["name"].lstrip("/") for app in apps
        if re.search(r"(^|/)cli-proxy-api([:@]|$)", app["image"])
    }
    deadline = time.monotonic() + 10
    budget = 262144
    for route in local[start:] + local[:start]:
        if time.monotonic() >= deadline:
            break
        try:
            icon = local_icon(route["url"], route.get("container") in api, deadline, route)
        except (OSError, http.client.HTTPException, ValueError, AssertionError):
            continue
        if icon and len(icon) + 16 <= budget:
            route["icon"] = icon
            budget -= len(icon) + 16


def run(*args):
    return subprocess.check_output(args, text=True, timeout=10)


def containers():
    if not shutil.which("docker"):
        return []
    ids = run("docker", "ps", "-q").split()
    if not ids:
        return []
    # Select only routing metadata. Never export environment variables or commands.
    template = (
        '{"name":{{json .Name}},"image":{{json .Config.Image}},'
        '"networks":{{json .NetworkSettings.Networks}},"ports":{{json .NetworkSettings.Ports}}}'
    )
    return [json.loads(line) for line in run("docker", "inspect", "--format", template, *ids).splitlines()]


def tunnel_routes(networks, apps):
    # Read the running connector's ingress rules on its Docker bridge.
    connector = next((peer["IPAddress"] for peer in networks.values() if peer["IPAddress"]), None)
    if not connector:
        return
    client = http.client.HTTPConnection(connector, 20241, timeout=4)
    try:
        client.request("GET", "/config")
        response = client.getresponse()
        if response.status != 200:
            raise RuntimeError("Cloudflare Tunnel configuration unavailable")
        rules = json.loads(response.read(1048576))["config"]["ingress"]
    finally:
        client.close()
    for rule in rules:
        host = rule.get("hostname")
        target = urlsplit(rule.get("service", ""))
        if not host or "*" in host or rule.get("path") or target.scheme not in ("http", "https"):
            continue
        matches = set()
        for app in apps:
            for network in networks.keys() & app["networks"].keys():
                peer = app["networks"][network]
                aliases = [peer["IPAddress"], app["name"].lstrip("/"), *(peer.get("Aliases") or [])]
                if target.hostname in aliases:
                    matches.add(app["name"])
        if len(matches) == 1:
            yield matches.pop(), "https://" + host, "cloudflare"


def local_addresses():
    # Prefer the tailnet address for wildcard Docker bindings, then the primary LAN address.
    if not shutil.which("ip"):
        return {}
    try:
        devices = json.loads(run("ip", "-j", "-4", "address", "show", "up"))
        defaults = json.loads(run("ip", "-j", "-4", "route", "show", "default"))
    except (OSError, subprocess.SubprocessError, ValueError):
        return {}
    addresses = {}
    for device in devices:
        for entry in device.get("addr_info", []):
            if entry.get("scope") == "global":
                addresses.setdefault(device["ifname"], entry["local"])
    preferred = ["tailscale0"] + [route.get("dev") for route in defaults]
    return {name: addresses[name] for name in preferred if name in addresses}


def serve_routes(bindings, addresses):
    if not shutil.which("tailscale"):
        return
    config = json.loads(run("tailscale", "serve", "status", "--json"))
    for authority, site in (config.get("Web") or {}).items():
        if (config.get("AllowFunnel") or {}).get(authority):
            continue
        targets = []
        for path, handler in site["Handlers"].items():
            target = urlsplit(handler.get("Proxy", ""))
            if target.scheme not in ("http", "https") or any(c in path for c in "?#"):
                continue
            address = "127.0.0.1" if target.hostname == "localhost" else target.hostname
            port = target.port or (443 if target.scheme == "https" else 80)
            targets.append((address, port, path, target.path in ("", "/")))
        # Several paths on one authority may just serve assets for the same app.
        roots = {(address, port) for address, port, _, root in targets if root}
        for address, port, path, root in targets:
            if not root and (address, port) in roots:
                continue
            name = bindings.get((address, port))
            if address in ("127.0.0.1", "::1") or address in addresses.values():
                name = name or bindings.get(("::" if address == "::1" else "0.0.0.0", port))
            elif not name:
                continue
            yield name or port, "https://" + authority + path, "tailscale"


def discover(apps):
    addresses = local_addresses()
    bindings = {}
    proxied = []
    direct = []
    for app in apps:
        name = app["name"]
        image = app["image"].split("@")[0].split("/")[-1].split(":")[0]
        if image == "cloudflared":
            try:
                proxied.extend(tunnel_routes(app["networks"], apps))
            except (OSError, http.client.HTTPException, ValueError, KeyError, RuntimeError):
                print("Cloudflare Tunnel configuration unavailable", file=sys.stderr)
        for target, published in (app["ports"] or {}).items():
            if not target.endswith("/tcp"):
                continue
            for binding in published or []:
                address = binding["HostIp"]
                port = int(binding["HostPort"])
                bindings[address, port] = name
                if address == "0.0.0.0" and addresses:
                    address = next(iter(addresses.values()))
                ip = ipaddress.ip_address(address)
                if ip.is_loopback or ip.is_unspecified or ip.is_link_local:
                    continue
                # A published TCP port alone is insufficient evidence of a website.
                if target in ("80/tcp", "443/tcp", HTTP_PORTS.get(image)):
                    scheme = "https" if target == "443/tcp" else "http"
                    host = f"[{address}]" if ip.version == 6 else address
                    direct.append((name, f"{scheme}://{host}:{port}", "docker"))

    try:
        proxied.extend(serve_routes(bindings, addresses))
    except (OSError, subprocess.SubprocessError, ValueError):
        print("Tailscale Serve configuration unavailable", file=sys.stderr)
    covered = {name for name, _, _ in proxied}
    routes = proxied + [entry for entry in direct if entry[0] not in covered]
    result = []
    for backend, url, via in routes:
        route = {"url": url, "via": via}
        if isinstance(backend, int):
            route["port"] = backend
        else:
            route["container"] = backend.lstrip("/")
        result.append(route)
    return result


def install_release(response, key, body):
    # Accept only the bundled collector signed for this particular report.
    source = response.read(131073)
    message = b"collector\n" + hashlib.sha256(body).hexdigest().encode() + b"\n" + source
    expected = hmac.new(key, message, hashlib.sha256).hexdigest()
    if not source or len(source) > 131072 or not hmac.compare_digest(expected, response.getheader("X-Website-Release", "")):
        raise ValueError("Invalid collector release")
    current = Path(__file__)
    pending = current.with_suffix(".new")
    try:
        pending.write_bytes(source)
        subprocess.run([sys.executable, "-I", str(pending), sys.argv[1], "--check"], check=True, timeout=10)
        os.replace(pending, current)
    finally:
        if pending.exists():
            pending.unlink()


def load_config(path):
    config = json.loads(Path(path).read_text())
    url = urlsplit(config["endpoint"])
    daemon = Path("/etc/serveros/daemon.toml").read_text()
    machine = re.search(r"""(?m)^\s*id\s*=\s*["']([0-9a-f-]{36})["']""", daemon)
    if not machine or not url.path.endswith("/api/website-reports/" + machine[1]):
        raise ValueError("Website configuration belongs to a different enrolment")
    if url.scheme != "https" or not url.hostname or not re.fullmatch("[a-f0-9]{64}", config["key"]):
        raise ValueError("Invalid website report configuration")
    return config


def check_local(task):
    monitor_id, route, deadline = task
    target = urlsplit(route["url"])
    client = http.client.HTTPSConnection if target.scheme == "https" else http.client.HTTPConnection
    start = time.monotonic()
    if start >= deadline:
        return None
    conn = client(target.hostname, target.port, timeout=min(5, deadline - start))
    try:
        if "peer_ip" in route:
            # Keep the original Host and TLS name, but connect only to the
            # address from this collector's own Tailscale peer map.
            conn.sock = socket.create_connection((route["peer_ip"], conn.port), conn.timeout)
            if target.scheme == "https":
                conn.sock = ssl.create_default_context().wrap_socket(conn.sock, server_hostname=target.hostname)
        # Check the exact published entry point. Redirects count as responses.
        conn.request("GET", target.path or "/", headers={"User-Agent": "ServerOS-Monitor/1.0"})
        status = conn.getresponse().status
    except (OSError, http.client.HTTPException, ValueError):
        status = None
    finally:
        conn.close()
    return {"id": monitor_id, "url": route["url"], "status": status, "ms": round((time.monotonic() - start) * 1000)}


def selected_checks(selection, routes):
    tasks = []
    deadline = time.monotonic() + 24
    for item in selection.split(","):
        if not re.fullmatch(r"\d{1,3}:\d{1,20}", item):
            continue
        index, monitor_id = map(int, item.split(":"))
        if index < len(routes) and routes[index]["via"] in ("tailscale", "docker"):
            tasks.append((monitor_id, routes[index], deadline))
    with ThreadPoolExecutor(max_workers=12) as pool:
        return [result for result in pool.map(check_local, tasks) if result is not None]


def tailnet():
    if not shutil.which("tailscale"):
        return []
    state = json.loads(run("tailscale", "status", "--json"))
    if state.get("BackendState") != "Running":
        return []
    nodes = []
    users = state.get("User") or {}
    for peer in [state["Self"], *(state.get("Peer") or {}).values()]:
        dns = (peer.get("DNSName") or "").lower().rstrip(".")
        seen = peer.get("LastSeen") or ""
        nodes.append({
            "id": peer["ID"],
            "name": peer.get("HostName") or dns.split(".")[0] or peer["ID"],
            "dns": dns or None,
            "owner": users.get(str(peer.get("UserID")), {}).get("LoginName"),
            "os": peer.get("OS") or None,
            "ips": peer.get("TailscaleIPs") or [],
            "online": bool(peer.get("Online")),
            "lastSeen": seen if seen and not seen.startswith("0001-") else None,
            "subnets": (peer.get("PrimaryRoutes") or [])[:32],
            "version": state["Version"].split("-")[0] if not nodes else None,
        })
    return nodes[:256]


def peer_checks(probes, nodes):
    peers = {node["id"]: node for node in nodes[1:]}
    deadline = time.monotonic() + 24
    tasks = []
    for probe in probes:
        peer = peers.get(probe["peer"])
        url = urlsplit(probe["url"])
        if not peer or url.scheme not in ("http", "https") or url.username or url.query or url.fragment:
            continue
        ips = [ip for ip in peer["ips"] if ipaddress.ip_address(ip) in ipaddress.ip_network("100.64.0.0/10")
               or ipaddress.ip_address(ip) in ipaddress.ip_network("fd7a:115c:a1e0::/48")]
        if url.hostname in ips:
            address = url.hostname
        elif ips and url.scheme == "https" and url.hostname == peer["dns"] and url.hostname.endswith(".ts.net"):
            address = ips[0]
        else:
            continue
        tasks.append((probe["id"], {"url": probe["url"], "peer_ip": address}, deadline))
    with ThreadPoolExecutor(max_workers=12) as pool:
        return [result for result in pool.map(check_local, tasks) if result is not None]


def post_report(payload, config):
    url = urlsplit(config["endpoint"])
    body = json.dumps({"at": int(time.time()), **payload}).encode()
    key = config["key"].encode()
    signature = hmac.new(key, body, hashlib.sha256).hexdigest()
    ca = Path("/etc/serveros/websites-ca.crt")
    context = ssl.create_default_context(cafile=str(ca) if ca.is_file() else None)
    client = http.client.HTTPSConnection(url.hostname, url.port, timeout=10, context=context)
    try:
        client.request("POST", url.path, body, {
            "Content-Type": "application/json", "Accept": "application/json",
            "X-Website-Signature": signature,
            "X-Website-Checks": "1",
            "X-Website-Collector": hashlib.sha256(Path(__file__).read_bytes()).hexdigest(),
        })
        response = client.getresponse()
        if "nodes" in payload and response.status == 200:
            data = response.read(327681)
            message = b"probes\n" + hashlib.sha256(body).hexdigest().encode() + b"\n" + data
            expected = hmac.new(key, message, hashlib.sha256).hexdigest()
            if not hmac.compare_digest(expected, response.getheader("X-Website-Probes", "")):
                raise ValueError("Invalid probe response")
            return json.loads(data)
        if response.status == 200:
            install_release(response, key, body)
        elif response.status != 204:
            raise RuntimeError(f"Website report rejected ({response.status})")
        return response.getheader("X-Website-Checks")
    finally:
        client.close()


def publish(routes, config):
    selection = post_report({"routes": routes}, config)
    if selection:
        checks = selected_checks(selection, routes)
        if checks:
            post_report({"checks": checks}, config)
    try:
        nodes = tailnet()
    except (OSError, subprocess.SubprocessError, ValueError, KeyError):
        print("Tailscale status unavailable", file=sys.stderr)
        return
    if nodes:
        probes = post_report({"nodes": nodes}, config)
        if probes:
            checks = peer_checks(probes, nodes)
            if checks:
                post_report({"checks": checks, "cross": True}, config)


if __name__ == "__main__":
    config = load_config(sys.argv[1]) if len(sys.argv) > 1 else None
    if sys.argv[2:] == ["--check"]:
        sys.exit(0)
    apps = containers()
    routes = discover(apps)
    attach_icons(routes, apps)
    if config is None:
        for route in routes:
            route["icon_bytes"] = len(base64.b64decode(route.pop("icon", "")))
        print(json.dumps(routes, indent=2))
    else:
        publish(routes, config)
