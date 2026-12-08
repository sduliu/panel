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
