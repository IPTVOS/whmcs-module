#!/usr/bin/env bash
# Builds the WHMCS module's zip: iptvos-whmcs-<version>.zip with both modules,
# modules/servers/iptvos/ (provisioning, and the shared lib/) and
# modules/addons/iptvos/ (IPTV OS Manager), each with LICENSE, README.md and
# CHANGELOG.md (and its whmcs.json and logo.png, the card in WHMCS' Apps &
# Integrations), to unpack into the WHMCS folder. The version is
# Module::VERSION (lib/Service.php), the addon's too; the files carry the
# author time of the last commit that changed one of them, so the same
# files give the same zip (a commit to scripts/ or tests/ does not change
# it, nor does a rebase).
#
#   ./build.sh [OUTDIR]     default dist/
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
OUT="${1:-$HERE/dist}"
VERSION="$(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" "$HERE/modules/servers/iptvos/lib/Service.php")"
[ -n "$VERSION" ] || { echo "no Module::VERSION in lib/Service.php" >&2; exit 1; }
grep -q "^## $VERSION\b" "$HERE/CHANGELOG.md" || { echo "CHANGELOG.md has no section ## $VERSION" >&2; exit 1; }
EPOCH="$(git -C "$HERE" log -1 --format=%at -- modules LICENSE README.md CHANGELOG.md 2>/dev/null || true)"
mkdir -p "$OUT"
ZIP="$OUT/iptvos-whmcs-$VERSION.zip"
python3 - "$HERE" "$ZIP" "${EPOCH:-315532800}" <<'EOF'
import os, sys, time, zipfile
here, out, epoch = sys.argv[1], sys.argv[2], int(sys.argv[3])
stamp = time.gmtime(max(epoch, 315532800))[:6]
files = [(f, mod + f) for mod in ("modules/servers/iptvos/", "modules/addons/iptvos/") for f in ("LICENSE", "README.md", "CHANGELOG.md")]
for root, dirs, names in os.walk(os.path.join(here, "modules")):
    dirs.sort()
    files += [(os.path.relpath(os.path.join(root, n), here),) * 2 for n in sorted(names)]
tmp = out + ".tmp"
with zipfile.ZipFile(tmp, "w", zipfile.ZIP_DEFLATED) as z:
    for f, name in files:
        info = zipfile.ZipInfo(name, stamp)
        info.external_attr = 0o644 << 16
        info.compress_type = zipfile.ZIP_DEFLATED
        with open(os.path.join(here, f), "rb") as fh:
            z.writestr(info, fh.read())
os.replace(tmp, out)
print(out, len(files), "files")
EOF
