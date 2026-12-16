# Included in the self-hosted installer after verification of the daemon.
install_websites() {
  umask 077
  local state=/var/lib/serveros/websites
  local config=/etc/serveros/websites.json
  local units=/etc/systemd/system
  if [ -z "${1:-}" ]; then
    printf 'serveros-websites:%s' "$TOKEN" | sha256sum | cut -c1-64 | tr -d '\n' |
      curl -fsS --retry 3 --max-time 25 ${PANEL_CA:+--cacert "$PANEL_CA"} -H 'Content-Type: text/plain' \
        --data-binary @- -o "$TMP/websites.json" "${PANEL%/}/api/website-reports/setup"
    if [ ! -s "$TMP/websites.json" ]; then
      say "Website discovery disabled by machine policy"
      return 0
    fi
  else
    install -m 600 "$1" "$TMP/websites.json"
  fi

  if [ ! -x /usr/bin/python3 ]; then
    say "Installing Python 3 for website discovery"
    if command -v apt-get >/dev/null; then
      apt-get update -qq
      DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends python3
    elif command -v dnf >/dev/null; then
      dnf install -y python3
    elif command -v zypper >/dev/null; then
      zypper --non-interactive install python3
    else
      fail "Website discovery requires Python 3."
    fi
  fi
  install -d -m 700 "$state"
  cat > "$TMP/collector.py" <<'WEBSITE_COLLECTOR'
__WEBSITE_COLLECTOR__
WEBSITE_COLLECTOR
  /usr/bin/python3 -I "$TMP/collector.py" "$TMP/websites.json" --check
  if [ -n "${PANEL_CA:-}" ]; then
    install -m 600 "$PANEL_CA" /etc/serveros/websites-ca.crt
  else
    rm -f /etc/serveros/websites-ca.crt
  fi
  install -m 600 "$TMP/websites.json" "$config.new"
  mv -f "$config.new" "$config"
  install -m 600 "$TMP/collector.py" "$state/collector.new"
  mv -f "$state/collector.new" "$state/collector.py"

  cat > "$TMP/serveros-websites.service" <<'SERVICE'
[Unit]
Description=Report website routes and icons to ServerOS
After=network-online.target serverosd.service docker.service tailscaled.service
ConditionPathExists=/etc/serveros/daemon.toml
ConditionPathExists=/etc/serveros/websites.json

[Service]
Type=oneshot
ExecStart=/usr/bin/python3 -I /var/lib/serveros/websites/collector.py /etc/serveros/websites.json
TimeoutStartSec=90
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ReadWritePaths=/var/lib/serveros/websites
ProtectHome=true
UMask=0077
SERVICE
  cat > "$TMP/serveros-websites.timer" <<'TIMER'
[Unit]
Description=Refresh ServerOS websites every five minutes

[Timer]
OnBootSec=90s
OnUnitActiveSec=5min
AccuracySec=10s

[Install]
WantedBy=timers.target
TIMER
  install -m 644 "$TMP/serveros-websites.service" "$TMP/serveros-websites.timer" "$units/"
  systemctl daemon-reload
  systemctl enable --now serveros-websites.timer
  systemctl start serveros-websites.service
  say "Website discovery enabled"
}
