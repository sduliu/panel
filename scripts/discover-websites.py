#!/usr/bin/env python3
"""Collect local routes. Run without arguments for a preview, or pass a root-only
JSON file with the machine's HTTPS report endpoint and signing key to publish.
"""

import hashlib
import hmac
import http.client
import ipaddress
import json
import shutil
import subprocess
import sys
import time
from pathlib import Path
from urllib.parse import urlsplit

HTTP_PORTS = {
    "cpa-manager-plus": "18317/tcp",
    "cli-proxy-api": "8317/tcp",
    "komari": "25774/tcp",
}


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
    routes = discover(containers())
    if len(sys.argv) == 1:
        print(json.dumps(routes, indent=2))
    else:
        publish(routes, json.loads(Path(sys.argv[1]).read_text()))
