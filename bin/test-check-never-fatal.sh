#!/usr/bin/env bash
# Proves bin/check-never-fatal.php can FAIL: a setAccessible split across lines,
# and a call inside a brand-new top-level folder, must both be caught.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/includes" "$tmp/newfolder" "$tmp/bin"
cp -R "$here/lib" "$tmp/bin/lib"
printf '<?php\n$r = new ReflectionProperty( "A", "b" );\n$r\n\t->setAccessible\n\t/* split */ ( true );\n' > "$tmp/includes/a.php"
php "$here/check-never-fatal.php" "$tmp" >/dev/null 2>&1 && { echo "FAIL: split setAccessible not caught"; exit 1; }
rm "$tmp/includes/a.php"; printf '<?php\n$x = mb_strtolower( $s );\n' > "$tmp/newfolder/b.php"
php "$here/check-never-fatal.php" "$tmp" >/dev/null 2>&1 && { echo "FAIL: unguarded call in a new top-level folder not caught"; exit 1; }
rm "$tmp/newfolder/b.php"
php "$here/check-never-fatal.php" "$tmp" >/dev/null 2>&1 || { echo "FAIL: clean tree rejected"; exit 1; }
echo "check-never-fatal self-test: OK (split call caught, new folder scanned, clean tree passes)"
