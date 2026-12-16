#!/usr/bin/env bash
set -euo pipefail

image="${1:?Pass the locally built image tag}"
expected_version="${2:-}"

# This only starts disposable containers on the GitHub runner.
if [ -n "$expected_version" ]; then
  actual_version="$(docker run --rm --entrypoint cat "$image" /app/VERSION)"
  [ "$actual_version" = "$expected_version" ] || {
    echo "VERSION mismatch: $actual_version != $expected_version" >&2
    exit 1
  }
fi

docker run --rm -i --entrypoint php "$image" <<'PHP'
<?php
$translations = json_decode(file_get_contents('/app/lang/zh-CN.json'), true, 512, JSON_THROW_ON_ERROR);
foreach (['Machines' => '机器', 'Welcome' => '欢迎', 'Account' => '账户'] as $key => $expected) {
    if (($translations[$key] ?? null) !== $expected) {
        throw new RuntimeException("Unexpected Chinese translation for {$key}");
    }
}
if (count($translations) < 7000) {
    throw new RuntimeException('Chinese translation file is incomplete');
}
require '/app/vendor/autoload.php';
foreach (['resources/daemon/websites.sh', 'scripts/discover-websites.py'] as $file) {
    if (!is_file('/app/'.$file) || !filesize('/app/'.$file)) {
        throw new RuntimeException('Website discovery installer is incomplete: '.$file);
    }
}
if (Composer\InstalledVersions::isInstalled('serveroshq/panel-ee')) {
    throw new RuntimeException('This build must contain community code only');
}
$manifest = json_decode(file_get_contents('/app/public/build/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
if ($manifest === []) {
    throw new RuntimeException('Frontend build manifest is empty');
}
foreach ($manifest as $entry) {
    if (!is_file('/app/public/build/'.$entry['file'])) {
        throw new RuntimeException('Frontend asset is missing: '.$entry['file']);
    }
}
echo 'Chinese translations, community edition and frontend assets verified.', PHP_EOL;
PHP

docker run --rm --entrypoint php "$image" artisan --version
docker run --rm --entrypoint /usr/local/bin/serveros-gateway "$image" --help

# Start the built panel once with disposable PostgreSQL and Redis on the
# runner. This never touches a real server or database.
smoke_dir="$(mktemp -d)"
project="serveros-smoke-$RANDOM"
cleanup() {
  (cd "$smoke_dir" 2>/dev/null && docker compose --env-file .env -p "$project" down -v --remove-orphans >/dev/null 2>&1) || true
  rm -rf "$smoke_dir"
}
trap cleanup EXIT

docker run --rm --entrypoint cat "$image" /app/docker/self-hosted/compose.yaml > "$smoke_dir/compose.yaml"
app_key="base64:$(head -c 32 /dev/urandom | base64)"
cat > "$smoke_dir/.env" <<EOF
SERVEROS_IMAGE=$image
SERVEROS_DOMAIN=panel.test
CADDY_GLOBAL_OPTIONS=local_certs
GATEWAY_PANEL_CA=/gateway/panel-ca.crt
APP_KEY=$app_key
DB_PASSWORD=smoke-db-password
REDIS_PASSWORD=smoke-redis-password
DAEMON_GATEWAY_SECRET=smoke-gateway-secret
HTTP_BIND=127.0.0.1
HTTP_PORT=18080
HTTPS_BIND=127.0.0.1
HTTPS_PORT=18443
GATEWAY_BIND=127.0.0.1
GATEWAY_PORT=28443
EOF

cat > "$smoke_dir/cache-tool.php" <<'PHP'
<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$key = App\Support\SchedulerHeartbeat::KEY;
match ($argv[1] ?? '') {
    'forget' => Illuminate\Support\Facades\Cache::forget($key),
    'expired' => Illuminate\Support\Facades\Cache::forever($key, time() - 181),
    'current' => Illuminate\Support\Facades\Cache::forever($key, time()),
    'other-prefix' => Illuminate\Support\Facades\Redis::connection('cache')->set('other-prefix-'.$key, (string) time()),
    'mark-setup' => app(App\Support\Install\Installer::class)->markSetUp(),
    default => throw new InvalidArgumentException('unknown cache action'),
};
PHP

(
  cd "$smoke_dir"
  startup_failed() {
    echo "$1" >&2
    shift
    docker compose --env-file .env -p "$project" ps --all >&2 || true
    docker compose --env-file .env -p "$project" logs --no-color --tail=100 "$@" >&2 || true
    exit 1
  }

  timeout 8m docker compose --env-file .env -p "$project" up -d || startup_failed 'Compose startup failed'
  containers=()
  for service in db redis web scheduler queue gateway; do
    id="$(docker compose --env-file .env -p "$project" ps --all --quiet "$service")" || startup_failed "Could not look up $service" "$service"
    [ -n "$id" ] || startup_failed "Missing container for $service" "$service"
    containers+=("$id")
  done

  # Queue and gateway have no healthcheck. Inspect all six together on every poll.
  format='{{index .Config.Labels "com.docker.compose.service"}} {{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}'
  deadline=$((SECONDS + 180))
  while :; do
    states="$(docker inspect --format "$format" "${containers[@]}")" || startup_failed 'Could not inspect smoke containers'
    pending=()
    while read -r service state readiness; do
      case "$service:$state:$readiness" in
        *:exited:*|*:dead:*|*:restarting:*|*:*:unhealthy)
          startup_failed "$service failed startup (state=$state, readiness=$readiness)" "$service" ;;
        *:running:healthy|queue:running:*|gateway:running:*) ;;
        *) pending+=("$service") ;;
      esac
    done <<< "$states"
    if [ "${#pending[@]}" -eq 0 ]; then
      # The gateway entrypoint can be running while it waits for web to publish the CA.
      if docker compose --env-file .env -p "$project" exec -T web curl -fsS --max-time 3 -o /dev/null http://gateway:8090/healthz; then
        break
      fi
      pending+=(gateway)
    fi
    (( SECONDS < deadline )) || startup_failed "Timed out waiting for ${pending[*]}" "${pending[@]}"
    sleep 1
  done

  web_status="$(docker compose --env-file .env -p "$project" exec -T web curl -sS -o /dev/null -w '%{http_code}' http://127.0.0.1:8081/up)"
  [ "$web_status" = 200 ] || {
    echo "web /up returned $web_status, expected 200" >&2
    exit 1
  }

  docker compose --env-file .env -p "$project" exec -T redis sh -c 'REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli -n 1 --scan --pattern "*system:scheduler-heartbeat" | grep -q .'
  if docker compose --env-file .env -p "$project" exec -T redis sh -c 'REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli -n 0 --scan --pattern "*system:scheduler-heartbeat" | grep -q .'; then
    echo 'scheduler heartbeat unexpectedly exists in Redis DB 0' >&2
    exit 1
  fi

  docker compose --env-file .env -p "$project" exec -T web sh -c 'cat > /tmp/cache-tool.php' < cache-tool.php
  cache_tool() {
    docker compose --env-file .env -p "$project" exec -T web php /tmp/cache-tool.php "$1"
  }

  expect_gateway_hello() {
    local expected="$1" status
    status="$(docker compose --env-file .env -p "$project" exec -T gateway sh -c \
      'curl -sS --max-time 15 --proto "=https" --cacert "$GATEWAY_PANEL_CA" -o /dev/null -w "%{http_code}" -X POST "${GATEWAY_PANEL_URL%/}/api/gateway/hello"')" \
      || startup_failed 'Gateway HTTPS request to /api/gateway/hello failed' gateway web
    [ "$status" = "$expected" ] || startup_failed "Gateway HTTPS /api/gateway/hello returned $status, expected $expected" gateway web
  }

  expect_gateway_hello 503
  tunnel_status="$(docker compose --env-file .env -p "$project" exec -T scheduler curl -sS -o /dev/null -w '%{http_code}' -X POST http://web:8080/api/gateway/hello)"
  [ "$tunnel_status" = 503 ] || {
    echo "Tunnel origin /api/gateway/hello returned $tunnel_status before setup, expected 503" >&2
    exit 1
  }
  cache_tool mark-setup
  expect_gateway_hello 401
  tunnel_status="$(docker compose --env-file .env -p "$project" exec -T scheduler curl -sS -o /dev/null -w '%{http_code}' -X POST http://web:8080/api/gateway/hello)"
  [ "$tunnel_status" = 401 ] || {
    echo "Tunnel origin /api/gateway/hello without a secret returned $tunnel_status after setup, expected 401" >&2
    exit 1
  }

  health=(php /app/docker/self-hosted/scheduler-healthcheck.php)
  docker compose --env-file .env -p "$project" exec -T scheduler "${health[@]}"
  docker compose --env-file .env -p "$project" stop scheduler
  expect_unhealthy() {
    if docker compose --env-file .env -p "$project" exec -T web "${health[@]}"; then
      echo "scheduler healthcheck passed unexpectedly: $1" >&2
      exit 1
    fi
  }

  cache_tool forget
  expect_unhealthy missing-heartbeat
  cache_tool other-prefix
  expect_unhealthy other-prefix-only
  cache_tool expired
  expect_unhealthy expired-heartbeat
  cache_tool current
  docker compose --env-file .env -p "$project" exec -T web "${health[@]}"

  gateway_id="$(docker compose --env-file .env -p "$project" ps --all --quiet gateway)" || startup_failed 'Could not find gateway' gateway
  gateway_state="$(docker inspect --format '{{.State.Status}} {{.RestartCount}}' "$gateway_id")" || startup_failed 'Could not inspect gateway' gateway
  [ "$gateway_state" = 'running 0' ] || startup_failed "Expected gateway running with zero restarts, got $gateway_state" gateway
)

echo 'Disposable compose startup, gateway route and scheduler heartbeat checks verified.'
