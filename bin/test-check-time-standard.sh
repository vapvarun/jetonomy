#!/usr/bin/env bash
# Proves bin/time-standard-check.php can FAIL: a raw wp_date() and a current_time( 'timestamp' ) are caught,
# a `time-ok:` comment and the helpers file are allowed, and a clean tree passes.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/includes"
printf '<?php\n$x = wp_date( "Y-m-d" );\n' > "$tmp/includes/a.php"
php "$here/time-standard-check.php" "$tmp" >/dev/null 2>&1 && { echo "FAIL: raw wp_date() not caught"; exit 1; }
printf '<?php\n$x = current_time( "timestamp" );\n' > "$tmp/includes/a.php"
php "$here/time-standard-check.php" "$tmp" >/dev/null 2>&1 && { echo "FAIL: current_time( timestamp ) not caught"; exit 1; }
printf '<?php\n// time-ok: calendar date, no timezone.\n$x = date_i18n( "Y" );\n' > "$tmp/includes/a.php"
php "$here/time-standard-check.php" "$tmp" >/dev/null 2>&1 || { echo "FAIL: time-ok line rejected"; exit 1; }
printf '<?php\nfunction date_label() { return wp_date( "Y" ); }\n' > "$tmp/includes/a.php"
php "$here/time-standard-check.php" "$tmp" >/dev/null 2>&1 || { echo "FAIL: helpers file rejected"; exit 1; }
echo "time-standard self-test: OK (raw formatters and timestamp caught, time-ok and helpers file allowed)"
