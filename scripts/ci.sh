#!/usr/bin/env bash
# The module's CI: what IPTV OS' own CI server (the local CI, not GitHub
# Actions) runs on every push to a pull request and to main, and what
# anyone runs by hand.
#
#   scripts/ci.sh                  everything, the log in ci-logs/ci-<time>.log
#   scripts/ci.sh --log FILE       the log there
#
# Steps: shellcheck on the scripts; test.sh on PHP 8.2, 8.3 and 8.4 (php -l,
# PHPUnit, PHPStan at level max, the library's coverage, the zip).
#
# Prints one line per step and the result; exit code 0 = all passed. Needs
# python3, shellcheck, php8.2, php (8.3, with pcov) and php8.4 and the phars of
# phpunit and phpstan in $IPTVOS_CI_HOME/tools (the CI server's
# scripts/ci/setup-tools.sh puts them there), or PHP_BINS, PHPUNIT_PHAR and
# PHPSTAN_PHAR as test.sh takes them. A missing tool fails its step.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT" || exit 2
CI_HOME="${IPTVOS_CI_HOME:-$(getent passwd "$(id -un)" | cut -d: -f6)/.local/share/iptvos-ci}"
LOG=""
while [ $# -gt 0 ]; do
  case "$1" in
    --log) LOG="$2"; shift 2 ;;
    *) echo "usage: scripts/ci.sh [--log FILE]" >&2; exit 2 ;;
  esac
done
[ -n "$LOG" ] || { mkdir -p ci-logs; LOG="ci-logs/ci-$(date +%Y%m%d-%H%M%S).log"; }
mkdir -p "$(dirname "$LOG")"; : > "$LOG"
LOG="$(cd "$(dirname "$LOG")" && pwd)/$(basename "$LOG")"

export PATH="$CI_HOME/tools/bin:$PATH"
# an agent run's BASH_ENV sets PATH again in every bash script (test.sh: no php)
unset GITHUB_ACTIONS BASH_ENV

TMP="$(mktemp -d "${TMPDIR:-/tmp}/whmcs-ci.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT
trap 'exit 130' INT TERM

START=$(date +%s)
PASSED="" FAILED=""
# step NAME COMMAND...: runs it, its output into the log, one line on stdout
step() {
  local name="$1"; shift
  local t0=$SECONDS rc
  ( "$@" ) > "$TMP/$name.out" 2>&1
  rc=$?
  { echo "===== $name (exit $rc, $((SECONDS - t0))s)"; cat "$TMP/$name.out"; echo; } >> "$LOG"
  if [ "$rc" = 0 ]; then
    PASSED="$PASSED $name"; printf 'ok    %-12s %4ss\n' "$name" "$((SECONDS - t0))"
  else
    FAILED="$FAILED $name"; printf 'FAIL  %-12s %4ss\n' "$name" "$((SECONDS - t0))"
    tail -15 "$TMP/$name.out" | sed 's/^/      | /'
  fi
}
need() { for t in "$@"; do command -v "$t" >/dev/null || { echo "missing tool: $t"; return 1; }; done; }

do_shell() {
  need shellcheck || return 1
  shellcheck -S warning ./*.sh scripts/*.sh && echo "shellcheck ok"
}
do_whmcs() {
  local t="$CI_HOME/tools"
  export PHP_BINS="${PHP_BINS:-php8.2 php php8.4}"
  export PHPUNIT_PHAR="${PHPUNIT_PHAR:-$t/phpunit.phar}" PHPSTAN_PHAR="${PHPSTAN_PHAR:-$t/phpstan.phar}"
  # shellcheck disable=SC2086 # the list of PHPs
  need $PHP_BINS python3 || return 1
  for f in "$PHPUNIT_PHAR" "$PHPSTAN_PHAR"; do [ -f "$f" ] || { echo "no $f"; return 1; }; done
  ./test.sh
}

{
  echo "CI of $(git rev-parse HEAD 2>/dev/null) ($(git log -1 --format=%s 2>/dev/null))"
  echo "started $(date -u +%FT%TZ) on $(hostname)"
} | tee -a "$LOG"
step shell do_shell
step whmcs do_whmcs

secs=$(( $(date +%s) - START ))
if [ -z "$FAILED" ]; then
  echo "PASSED in ${secs}s:$PASSED" | tee -a "$LOG"
  echo "log: $LOG"
  exit 0
fi
echo "FAILED in ${secs}s:$FAILED" | tee -a "$LOG"
echo "log: $LOG"
exit 1
