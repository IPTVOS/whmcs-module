#!/usr/bin/env bash
# The WHMCS module's checks: on every PHP given, each PHP file parses and
# PHPUnit (mocked panel, no WHMCS) passes; PHPStan at its strictest level
# (phpstan.neon); the library's line coverage (modules/servers/iptvos/lib) is
# at least 85 %; the zip builds with both modules. A missing tool fails.
#
#   integrations/whmcs/test.sh
#
#   PHP_BINS      the PHPs to test on, oldest first (default "php"); the local CI
#                 and GitHub test 8.2, 8.3 and 8.4, the PHPs WHMCS 9 runs on
#   PHPUNIT_PHAR  PHPUnit's phar, run with each PHP (default: the phpunit on
#                 PATH, only with PHP_BINS=php)
#   PHPSTAN_PHAR  PHPStan's phar, run with the newest PHP (default: phpstan on PATH)
#   COVERAGE_PHP  the PHP with pcov or Xdebug for the coverage (default: the
#                 first of PHP_BINS that has one, or that loads pcov with -d extension=pcov)
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
cd "$HERE"
PHP_BINS="${PHP_BINS:-php}"
PHPUNIT_PHAR="${PHPUNIT_PHAR:-}"
PHPSTAN_PHAR="${PHPSTAN_PHAR:-}"
MIN_COVERAGE=85
die() { echo "$*" >&2; exit 1; }
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT

# $1 = the PHP (may carry -d options), the rest PHPUnit's arguments
phpunit_with() {
  local php="$1"; shift
  if [ -n "$PHPUNIT_PHAR" ]; then
    # shellcheck disable=SC2086 # $php may be "php -d extension=pcov"
    $php "$PHPUNIT_PHAR" "$@"
  elif [ "$php" = php ]; then
    phpunit "$@"
  else
    die "PHPUNIT_PHAR is needed to run PHPUnit with $php"
  fi
}

newest=""
for php in $PHP_BINS; do
  command -v "$php" >/dev/null || die "no $php"
  echo "== $("$php" -r 'echo "PHP ", PHP_VERSION;') ($php)"
  while IFS= read -r f; do
    "$php" -l "$f" >/dev/null || { "$php" -l "$f"; exit 1; }
  done < <(find modules tests -name '*.php' | sort)
  echo "php -l ok"
  phpunit_with "$php" --configuration phpunit.xml --no-coverage
  newest="$php"
done

echo "== PHPStan"
if [ -n "$PHPSTAN_PHAR" ]; then
  "$newest" "$PHPSTAN_PHAR" analyse --configuration phpstan.neon --memory-limit=1G --no-progress
else
  command -v phpstan >/dev/null || die "no phpstan (PHPSTAN_PHAR or phpstan on PATH; scripts/ci/setup-tools.sh)"
  phpstan analyse --configuration phpstan.neon --memory-limit=1G --no-progress
fi

echo "== Coverage of the library (at least $MIN_COVERAGE %)"
cov="${COVERAGE_PHP:-}"
if [ -z "$cov" ]; then
  for php in $PHP_BINS; do
    for c in "$php" "$php -d extension=pcov"; do
      # shellcheck disable=SC2086
      if $c -r 'exit(extension_loaded("pcov") || extension_loaded("xdebug") ? 0 : 1);' >/dev/null 2>&1; then cov="$c"; break 2; fi
    done
  done
fi
[ -n "$cov" ] || die "no PHP with pcov or Xdebug for the coverage (COVERAGE_PHP; scripts/ci/setup-tools.sh puts pcov next to the local CI's php)"
XDEBUG_MODE=coverage phpunit_with "$cov -d pcov.enabled=1" --configuration phpunit.xml --coverage-clover "$TMP/clover.xml" >/dev/null
# shellcheck disable=SC2086
$cov tests/check-coverage.php "$TMP/clover.xml" "$MIN_COVERAGE"

echo "== Zip"
./build.sh "$TMP" | tee "$TMP/build.out"
python3 - "$(awk '{print $1}' "$TMP/build.out")" <<'PY'
import sys, zipfile
names = set(zipfile.ZipFile(sys.argv[1]).namelist())
need = ["modules/servers/iptvos/iptvos.php", "modules/servers/iptvos/lib/autoload.php", "modules/servers/iptvos/templates/overview.tpl",
        "modules/addons/iptvos/iptvos.php", "modules/servers/iptvos/assets/iptvos-client.css", "modules/servers/iptvos/assets/iptvos-client.js",
        "modules/addons/iptvos/hooks.php", "modules/addons/iptvos/assets/iptvos-admin.css"]
need += [m + f for m in ("modules/servers/iptvos/", "modules/addons/iptvos/") for f in ("LICENSE", "README.md", "CHANGELOG.md")]
need += ["modules/servers/iptvos/lang/%s%s.php" % (d, c) for d in ("", "manager/") for c in ("en", "de", "tr", "fr", "es")]
need += [m + f for m in ("modules/servers/iptvos/", "modules/addons/iptvos/") for f in ("whmcs.json", "logo.png")]
missing = [n for n in need if n not in names]
stray = [n for n in names if not n.startswith(("modules/servers/iptvos/", "modules/addons/iptvos/"))]
if missing or stray:
    sys.exit("zip: missing %s, not in a module folder %s" % (missing, stray))
print("zip ok:", len(names), "files, both modules")
PY
