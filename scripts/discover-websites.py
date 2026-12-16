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
import re
import shutil
import subprocess
import sys
import time
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import unquote_to_bytes, urljoin, urlsplit

HTTP_PORTS = {
    "cpa-manager-plus": "18317/tcp",
    "cli-proxy-api": "8317/tcp",
    "komari": "25774/tcp",
}

MAX_ICON = 65536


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


def icon_bytes(data):
    # A single large ICO frame can be a PNG, which the panel can resize directly.
    if data.startswith(b"\0\0\1\0\1\0") and len(data) > 32768:
        offset = int.from_bytes(data[18:22], "little")
        if data[offset:].startswith(b"\x89PNG\r\n\x1a\n"):
            data = data[offset:]
    if not data or len(data) > MAX_ICON:
        return None
    if data.startswith(b"\0\0\1\0") and len(data) > 32768:
        return None
    raster = data.startswith((b"\0\0\1\0", b"\x89PNG", b"\xff\xd8", b"GIF8", b"RIFF"))
    if raster or data.lstrip().startswith((b"<svg", b"<?xml")):
        return base64.b64encode(data).decode("ascii")
    return None


def local_icon(url, api, deadline):
    origin = urlsplit(url)

    def read(path, limit):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise TimeoutError
        client = http.client.HTTPSConnection if origin.scheme == "https" else http.client.HTTPConnection
        conn = client(origin.hostname, origin.port, timeout=min(remaining, 2))
        try:
            conn.request("GET", path, headers={"Accept-Encoding": "identity"})
            response = conn.getresponse()
            if response.status == 200:
                return response.read(limit), None
            return b"", response.getheader("Location") if 300 <= response.status < 400 else None
        finally:
            conn.close()

    def same_origin(base, href):
        target = urlsplit(urljoin(base, href))
        if (target.scheme, target.netloc) == (origin.scheme, origin.netloc):
            return target.path + ("?" + target.query if target.query else "")
        return None

    icon = icon_bytes(read("/favicon.ico", MAX_ICON + 1)[0])
    if icon:
        return icon
    path = "/management.html" if api else origin.path or "/"
    for _ in range(3):
        page, location = read(path, 131072)
        if not location:
            break
        path = same_origin(urljoin(url, path), location)
        if not path:
            return None
    parser = IconLinks()
    parser.feed(page.decode("utf-8", errors="replace"))
    for href in parser.links[:4]:
        if href.startswith("data:image/"):
            meta, _, value = href.partition(",")
            raw = base64.b64decode(value, validate=True) if meta.endswith(";base64") else unquote_to_bytes(value)
        else:
            src = same_origin(urljoin(url, path), href)
            if not src or src == "/favicon.ico":
                continue
            raw, _ = read(src, MAX_ICON + 1)
        icon = icon_bytes(raw)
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
            icon = local_icon(route["url"], route["container"] in api, deadline)
        except (OSError, http.client.HTTPException, ValueError, AssertionError):
            continue
        if icon and len(icon) + 16 <= budget:
            route["icon"] = icon
            budget -= len(icon) + 16


def run(*args):
    return subprocess.check_output(args, text=True, timeout=10)


def containers():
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


def serve_routes(bindings):
    if not shutil.which("tailscale"):
        return
    config = json.loads(run("tailscale", "serve", "status", "--json"))
    for authority, site in (config.get("Web") or {}).items():
        for path, handler in site["Handlers"].items():
            target = urlsplit(handler.get("Proxy", ""))
            if target.scheme not in ("http", "https"):
                continue
            address = "127.0.0.1" if target.hostname == "localhost" else target.hostname
            port = target.port or (443 if target.scheme == "https" else 80)
            name = bindings.get((address, port))
            if address == "127.0.0.1":
                name = name or bindings.get(("0.0.0.0", port))
            if name and not (config.get("AllowFunnel") or {}).get(authority):
                yield name, "https://" + authority + path, "tailscale"


def discover(apps):
    bindings = {}
    proxied = []
    direct = []
    for app in apps:
        name = app["name"]
        image = app["image"].split("@")[0].split("/")[-1].split(":")[0]
        if image == "cloudflared":
            proxied.extend(tunnel_routes(app["networks"], apps))
        for target, published in (app["ports"] or {}).items():
            if not target.endswith("/tcp"):
                continue
            for binding in published or []:
                address = binding["HostIp"]
                port = int(binding["HostPort"])
                bindings[address, port] = name
                ip = ipaddress.ip_address(address)
                if ip.is_loopback or ip.is_unspecified or ip.is_link_local:
                    continue
                # A published TCP port alone is insufficient evidence of a website.
                if target in ("80/tcp", "443/tcp", HTTP_PORTS.get(image)):
                    scheme = "https" if target == "443/tcp" else "http"
                    host = f"[{address}]" if ip.version == 6 else address
                    direct.append((name, f"{scheme}://{host}:{port}", "docker"))

    proxied.extend(serve_routes(bindings))
    covered = {name for name, _, _ in proxied}
    routes = proxied + [entry for entry in direct if entry[0] not in covered]
    return [{"container": name.lstrip("/"), "url": url, "via": via} for name, url, via in routes]


def publish(routes, config):
    url = urlsplit(config["endpoint"])
    if url.scheme != "https" or not url.hostname:
        raise ValueError("HTTPS report endpoint required")
    body = json.dumps({"at": int(time.time()), "routes": routes}).encode()
    signature = hmac.new(config["key"].encode(), body, hashlib.sha256).hexdigest()
    client = http.client.HTTPSConnection(url.hostname, url.port, timeout=10)
    try:
        client.request("POST", url.path, body, {
            "Content-Type": "application/json", "Accept": "application/json",
            "X-Website-Signature": signature,
        })
        status = client.getresponse().status
        if status != 204:
            raise RuntimeError(f"Website report rejected ({status})")
    finally:
        client.close()


if __name__ == "__main__":
    apps = containers()
    routes = discover(apps)
    attach_icons(routes, apps)
    if len(sys.argv) == 1:
        for route in routes:
            route["icon_bytes"] = len(base64.b64decode(route.pop("icon", "")))
        print(json.dumps(routes, indent=2))
    else:
        publish(routes, json.loads(Path(sys.argv[1]).read_text()))
