#!/usr/bin/env bash
# The WHMCS module's checks: every PHP file parses, PHPUnit (mocked panel,
# no WHMCS) passes, the zip builds. Needs php (8.1+) and phpunit 10 on PATH
# (scripts/ci/setup-tools.sh puts both into the local CI's tools).
#
#   integrations/whmcs/test.sh
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
cd "$HERE"
php --version | head -1
while IFS= read -r f; do
  php -l "$f" >/dev/null || { php -l "$f"; exit 1; }
done < <(find modules tests -name '*.php' | sort)
echo "php -l ok"
phpunit --configuration phpunit.xml
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
./build.sh "$TMP"
