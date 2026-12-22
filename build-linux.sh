#!/usr/bin/env bash
# Builds the WayBack launcher on Linux with Mono (mcs).
#
#   ./build-linux.sh          build dist/WayBack.exe
#   ./build-linux.sh --run    build and start it (requires mono + php)
#
# The launcher is .NET/WinForms code compiled for Mono. At runtime it needs:
#   - mono (to run the launcher)
#   - php with sqlite3/curl/gd/mbstring/xml (to run the bundled web server)
#   - wine (to run the 2014 Windows Roblox client/studio)
#   - 7z/7zz (optional, for .7z map archives)

set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
SRC="$ROOT/src"
DIST="$ROOT/dist"
OUT="$DIST/WayBack.exe"

if ! command -v mcs >/dev/null 2>&1; then
  echo "mcs not found. Install mono (e.g. sudo apt install mono-complete)." >&2
  exit 1
fi

STAMP="$(date '+%Y-%m-%d %H:%M:%S')"
cat > "$SRC/BuildInfo.cs" <<CS
// Generated (or updated) by build-linux.sh.
using System;

namespace WayBack14
{
    public static class BuildInfo
    {
        public const string Stamp = "$STAMP";

        public const string Version = "1.0.0";
    }
}
CS

mkdir -p "$DIST"

SRC_FILES=()
while IFS= read -r f; do SRC_FILES+=("$f"); done < <(ls "$SRC"/*.cs | sort)

echo "Building $OUT"
mcs -sdk:4 -platform:x86 -target:winexe -out:"$OUT" \
  -r:System.dll -r:System.Core.dll -r:System.Drawing.dll \
  -r:System.Windows.Forms.dll -r:System.Web.dll -r:System.Web.Extensions.dll \
  -win32icon:"$SRC/app.ico" \
  "${SRC_FILES[@]}"

echo "Built $OUT (stamped $STAMP)"

if [ "${1:-}" = "--run" ]; then
  if ! command -v mono >/dev/null 2>&1; then
    echo "mono not found." >&2
    exit 1
  fi
  cd "$DIST"
  exec mono "$OUT"
fi
