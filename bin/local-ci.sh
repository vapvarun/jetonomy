#!/usr/bin/env bash
# bin/local-ci.sh — single-command local CI for jetonomy + jetonomy-pro
#
# Mirrors what GitHub Actions would run (PHPStan + WPCS + PHPUnit), backed by
# the existing wp-env Docker stack already wired in .wp-env.json. Exits non-zero
# on any blocking gate failure so it can drop straight into a pre-push hook.
#
# Usage:
#   bin/local-ci.sh                    # default: stan + cs + unit tests (fast, ~30s after wp-env warm)
#   bin/local-ci.sh --no-combo         # skip the free+pro integration suite (on by default when ../jetonomy-pro exists)
#   bin/local-ci.sh --no-stan          # skip phpstan (it's the slowest)
#   bin/local-ci.sh --bootstrap        # one-time: composer install + npm install + wp-env start
#   bin/local-ci.sh --browser          # add Playwright smoke (requires MCP playwright)
#
# Gates (in order):
#   1. wp-env reachable (auto-start if not)
#   2. PHPStan free + pro (level 5/6, baselines honoured)
#   3. WPCS free + pro (staged or full)
#   4. PHPUnit unit suite (must be 100% green)
#   5. PHPUnit combo (free+pro) — on by default; it went unrun and red from 2.0.5 to 2.0.7 while opt-in
#   6. (optional) Playwright browser smoke
#
# Why not just run composer test? composer test runs PHPUnit only. This wraps
# every gate the build-release.sh would run pre-tag, but cheap enough to run
# routinely.

set -uo pipefail

# Resolve to plugin root regardless of where the script is called from.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PRO="$(cd "$ROOT/../jetonomy-pro" 2>/dev/null && pwd || echo "")"
cd "$ROOT"

# --- Flags ---------------------------------------------------------------
DO_STAN=1
DO_CS=1
DO_UNIT=1
DO_COMBO=$([ -n "$PRO" ] && echo 1 || echo 0)
DO_BOOTSTRAP=0
DO_BROWSER=0
for arg in "$@"; do
    case "$arg" in
        --combo)     DO_COMBO=1 ;;
        --no-combo)  DO_COMBO=0 ;;
        --no-stan)   DO_STAN=0 ;;
        --no-cs)     DO_CS=0 ;;
        --no-unit)   DO_UNIT=0 ;;
        --bootstrap) DO_BOOTSTRAP=1 ;;
        --browser)   DO_BROWSER=1 ;;
        --help|-h)
            sed -n '2,/^$/p' "$0" | sed 's/^# \?//'
            exit 0
            ;;
        *)
            echo "unknown flag: $arg" >&2
            exit 2
            ;;
    esac
done

# --- Pretty printing ----------------------------------------------------
RED=$(printf '\033[0;31m')
GREEN=$(printf '\033[0;32m')
YELLOW=$(printf '\033[0;33m')
BOLD=$(printf '\033[1m')
RESET=$(printf '\033[0m')

ok()    { printf '%s✓%s %s\n' "$GREEN" "$RESET" "$1"; }
fail()  { printf '%s✗%s %s\n' "$RED"   "$RESET" "$1"; }
warn()  { printf '%s!%s %s\n' "$YELLOW" "$RESET" "$1"; }
step()  { printf '\n%s== %s ==%s\n' "$BOLD" "$1" "$RESET"; }

FAILED_GATES=()

# --- Gate 0: bootstrap (one-time) ---------------------------------------
if [ "$DO_BOOTSTRAP" -eq 1 ]; then
    step "Bootstrap (composer + npm + wp-env)"
    composer install --no-interaction || { fail "composer install (free) failed"; exit 1; }
    [ -n "$PRO" ] && (cd "$PRO" && composer install --no-interaction) \
        || warn "skipping pro composer install (jetonomy-pro not present)"
    npm install --no-audit --no-fund || { fail "npm install failed"; exit 1; }
    npx wp-env start || { fail "wp-env start failed"; exit 1; }
    ok "Bootstrap complete"
fi

# --- Pre-flight: wp-env up? ---------------------------------------------
step "Pre-flight"
if ! docker ps --format '{{.Names}}' 2>/dev/null | grep -q tests-cli && ! curl -sSf -o /dev/null http://localhost:8889; then
    warn "wp-env tests environment not reachable; starting it"
    if ! npx wp-env start >/dev/null 2>&1; then
        # Everything else still runs; the summary stays red so nobody reads
        # a run without PHPUnit as a pass.
        fail "wp-env start failed (offline or Docker down): PHPUnit NOT RUN, every other gate continues"
        DO_UNIT=0
        DO_COMBO=0
        FAILED_GATES+=("phpunit-not-run: wp-env unavailable")
    fi
fi
[ "$DO_UNIT" -eq 1 ] && ok "wp-env reachable"

# Helper: returns 0 if PHPStan reported zero errors. Robust against the
# "PHPStan 2.x available" promo text that appends after the result block.
phpstan_clean() {
    local out
    out=$("$@" 2>&1)
    echo "$out" | grep -qE '\[OK\] No errors' && return 0
    echo "$out" | grep -qE 'Found 0 errors' && return 0
    return 1
}

# Helper: returns 0 if PHPCS reports zero ERRORS (warnings allowed).
# Errors-only matches what the pre-commit hook gates on; warnings are advisory.
phpcs_zero_errors() {
    local out
    out=$("$@" --report=summary --error-severity=1 --warning-severity=99 2>&1)
    if echo "$out" | grep -qE 'A TOTAL OF [1-9][0-9]* ERROR'; then
        return 1
    fi
    return 0
}

# --- Gate 1: PHPStan (free + pro) ---------------------------------------
if [ "$DO_STAN" -eq 1 ]; then
    step "PHPStan — free"
    if phpstan_clean vendor/bin/phpstan analyse --memory-limit=2G --no-progress; then
        ok "PHPStan free clean"
    else
        fail "PHPStan free reported errors"
        vendor/bin/phpstan analyse --memory-limit=2G --no-progress 2>&1 | grep -E '^\s+[0-9]+\s+|^Found' | head -10
        FAILED_GATES+=("phpstan-free")
    fi

    # Accept either config name. This used to test only phpstan.neon.dist while
    # jetonomy-pro ships phpstan.neon, so the Pro gate never ran once - and the
    # script still printed "All blocking gates passed", which is worse than
    # having no gate. When it was finally run it found 5 real findings.
    # A gate that can silently not-run must announce itself, hence the explicit
    # skip messages below.
    if [ -n "$PRO" ] && { [ -f "$PRO/phpstan.neon.dist" ] || [ -f "$PRO/phpstan.neon" ]; }; then
        if [ ! -x "$PRO/vendor/bin/phpstan" ]; then
            fail "PHPStan pro SKIPPED — $PRO/vendor/bin/phpstan missing (run 'composer install' in the pro repo)"
            FAILED_GATES+=("phpstan-pro-missing-deps")
        else
            step "PHPStan — pro"
            if (cd "$PRO" && phpstan_clean vendor/bin/phpstan analyse --memory-limit=2G --no-progress); then
                ok "PHPStan pro clean"
            else
                fail "PHPStan pro reported errors"
                FAILED_GATES+=("phpstan-pro")
            fi
        fi
    elif [ -n "$PRO" ]; then
        fail "PHPStan pro SKIPPED — no phpstan.neon(.dist) found in $PRO"
        FAILED_GATES+=("phpstan-pro-no-config")
    fi
fi

# --- Gate 2: WPCS (free + pro) -----------------------------------------
# Errors only. Warnings are advisory and printed but don't fail the gate.
if [ "$DO_CS" -eq 1 ]; then
    step "WPCS — free (errors only)"
    if phpcs_zero_errors vendor/bin/phpcs; then
        ok "WPCS free 0 errors"
    else
        fail "WPCS free has errors"
        vendor/bin/phpcs --report=summary --error-severity=1 --warning-severity=99 2>&1 | tail -8
        FAILED_GATES+=("wpcs-free")
    fi

    if [ -n "$PRO" ]; then
        step "WPCS — pro (errors only)"
        if (cd "$PRO" && phpcs_zero_errors vendor/bin/phpcs); then
            ok "WPCS pro 0 errors"
        else
            fail "WPCS pro has errors"
            (cd "$PRO" && vendor/bin/phpcs --report=summary --error-severity=1 --warning-severity=99 2>&1 | tail -8)
            FAILED_GATES+=("wpcs-pro")
        fi
    fi
fi

# --- Gate 2b: Cross-plugin guards (free + pro) --------------------------
# Every call into ANOTHER suite plugin must be guarded, in the same function,
# against the class it ACTUALLY calls. A guard that names a sibling class reads
# as careful, passes WPCS and PHPStan above, and fatals only on a site with the
# partner deactivated -- the one configuration nobody develops on. Calls into
# free Jetonomy from Pro are exempt: Pro cannot run without its base.
#
# Pro has no runner of its own, so it is gated from here alongside free.
step "Comment references (free + pro)"
if bin/check-comment-refs.sh && { [ -z "$PRO" ] || "$PRO/bin/check-comment-refs.sh"; }; then
    ok "no tracker/plan references in source"
else
    fail "tracker/plan references in source"
    FAILED_GATES+=("comment-refs")
fi

step "Never-fatal calls (free + pro)"
# setAccessible() is a no-op since PHP 8.1 and deprecated in 8.5. Calls into
# optional extensions go through the family gate bin/lib/extension-guard-check.php
# (its self-test runs first). Pro has no runner of its own here.
if php bin/check-never-fatal.php && { [ -z "$PRO" ] || php bin/check-never-fatal.php "$PRO"; }; then
    ok "no call that fatals or deprecates on a supported host"
else
    fail "never-fatal gate (php bin/check-never-fatal.php)"
    FAILED_GATES+=("never-fatal")
fi

step "Time standard (free + pro)"
# Every shown time goes through date_label(); raw wp_date()/date_i18n()/mysql2date() fail here (docs/standards/time.md).
if php bin/time-standard-check.php . ${PRO:+"$PRO"}; then
    ok "no raw time formatter outside the helpers"
else
    fail "time-standard gate (php bin/time-standard-check.php . <pro>)"
    FAILED_GATES+=("time-standard")
fi

step "Terminology nouns (free)"
if php bin/check-terminology.php >/dev/null; then
    ok "every user-facing noun follows Settings -> Terminology"
else
    php bin/check-terminology.php | tail -5
    fail "hardcoded terminology nouns"
    FAILED_GATES+=("terminology")
fi

step "Manifest freshness (free)"
if php bin/check-manifest-fresh.php >/dev/null 2>&1; then
    ok "manifest matches the code (hooks, AJAX, cron, routes, CLAUDE.md counts)"
else
    php bin/check-manifest-fresh.php 2>/dev/null | tail -8
    fail "manifest has drifted from the code"
    FAILED_GATES+=("manifest-fresh")
fi

step "Smoke runbook freshness (report; blocks at release)"
if php bin/check-runbook-fresh.php >/dev/null 2>&1; then
    ok "every runbook journey walked against the current code"
else
    php bin/check-runbook-fresh.php 2>/dev/null | tail -4
    warn "runbook journeys need a walk before the next release (bin/build-release.sh blocks on this)"
fi

step "Journey coverage, Free + Pro (report; blocks at release)"
if php bin/check-journey-coverage.php >/dev/null 2>&1; then
    ok "every shipped file is walked by a runbook journey"
else
    php bin/check-journey-coverage.php 2>/dev/null | grep -E '^journey-coverage'
    warn "shipped files with no journey: php bin/check-journey-coverage.php --list (bin/build-release.sh blocks on this)"
fi

step "Journey depth: every journey has a checklist, every stamp a complete walk (report; blocks at release)"
bash bin/test-check-journey-depth.sh >/dev/null 2>&1 || { fail "bin/check-journey-depth.php no longer fails when its rules are broken: bash bin/test-check-journey-depth.sh"; FAILED_GATES+=("journey-depth-selftest"); }
bash bin/test-check-never-fatal.sh >/dev/null 2>&1 || { fail "bin/check-never-fatal.php no longer fails when its rules are broken: bash bin/test-check-never-fatal.sh"; FAILED_GATES+=("never-fatal-selftest"); }
bash bin/test-check-time-standard.sh >/dev/null 2>&1 || { fail "bin/time-standard-check.php no longer fails when its rules are broken: bash bin/test-check-time-standard.sh"; FAILED_GATES+=("time-standard-selftest"); }
bash bin/test-check-runbook-fresh.sh >/dev/null 2>&1 || { fail "bin/check-runbook-fresh.php no longer behaves: bash bin/test-check-runbook-fresh.sh"; FAILED_GATES+=("runbook-fresh-selftest"); }
# Structure (ids, roles, refusals, escapes) blocks now; only walk records wait for release.
if ! php bin/check-journey-depth.php --structure >/dev/null 2>&1; then
    php bin/check-journey-depth.php --structure 2>/dev/null | tail -6
    fail "runbook structure is broken"
    FAILED_GATES+=("journey-structure")
fi
if php bin/check-journey-depth.php >/dev/null 2>&1; then
    ok "every journey has checks and every stamp is backed by a walk record"
else
    php bin/check-journey-depth.php 2>/dev/null | tail -2
    warn "journeys without checks or walks: php bin/check-journey-depth.php (bin/build-release.sh blocks on this)"
fi

step "Data layer (free)"
if bin/check-data-layer.sh; then
    ok "no new \$wpdb use outside models"
else
    fail "\$wpdb use outside models grew"
    FAILED_GATES+=("data-layer")
fi

step "Cross-plugin guards (free)"
if php bin/check-cross-plugin-guards.php; then
    ok "cross-plugin guards free clean"
else
    fail "unguarded partner call in free"
    FAILED_GATES+=("cross-plugin-guards-free")
fi

if [ -n "$PRO" ] && [ -f "$PRO/bin/check-cross-plugin-guards.php" ]; then
    step "Cross-plugin guards (pro)"
    if (cd "$PRO" && php bin/check-cross-plugin-guards.php); then
        ok "cross-plugin guards pro clean"
    else
        fail "unguarded partner call in pro"
        FAILED_GATES+=("cross-plugin-guards-pro")
    fi
fi

# --- Gate 3: PHPUnit unit suite ----------------------------------------
# Accepts: "OK (N tests...)" and "OK, but incomplete, skipped, or risky tests!"
# Skipped-only results (e.g. multisite tests on single-site bootstrap) are
# treated as passing -- only actual failures or errors block the gate.
if [ "$DO_UNIT" -eq 1 ]; then
    step "PHPUnit unit suite (must be 100% green)"
    UNIT_OUT_RAW=$(composer test:docker:unit 2>&1)
    if echo "$UNIT_OUT_RAW" | grep -qE "OK \([0-9]+ tests|OK, but incomplete, skipped"; then
        UNIT_OUT=$(echo "$UNIT_OUT_RAW" | grep -E "Tests: |OK" | tail -1)
        ok "PHPUnit unit clean — $UNIT_OUT (skipped: $(echo "$UNIT_OUT_RAW" | grep -oE "Skipped: [0-9]+" | tail -1 | grep -oE "[0-9]+" || echo 0))"
    else
        fail "PHPUnit unit suite has failures"
        echo "$UNIT_OUT_RAW" | grep -E "^[ ]*✘|FAILURES|Tests:" | tail -10
        FAILED_GATES+=("phpunit-unit")
    fi
fi

# --- Gate 3b: Queue proofs must RUN, never skip --------------------------
# The rest of the suite may skip (multisite-only cases); these may not: a proof that skips passes while proving
# nothing. With Pro present the Pro half (tests/pro/*Queue*, upgrade, web push) must run too.
if [ "$DO_UNIT" -eq 1 ]; then
    step "Queue proofs (no skips)"
    Q_FILTER='QueueTest|PublishRetryCapTest|DeactivationKeepsPromisedJobsTest|DueJobsRearmTest'
    [ -n "$PRO" ] && Q_FILTER="$Q_FILTER|ProQueueShimTest|UpgradeJobsTest|WebPushHardeningTest|WebPushNoDuplicatesTest"
    Q_OUT=$(npx wp-env run tests-cli --env-cwd=wp-content/plugins/jetonomy vendor/bin/phpunit --filter "$Q_FILTER" 2>&1)
    Q_SUM=$(echo "$Q_OUT" | grep -E "^OK|^Tests: " | tail -1)
    if echo "$Q_OUT" | grep -qE "^OK \([0-9]+ tests"; then
        ok "Queue proofs ran — $Q_SUM"
    else
        fail "Queue proofs failed or skipped — ${Q_SUM:-no summary}"
        FAILED_GATES+=("queue-proofs")
    fi
fi

# --- Gate 3c: script translations resolve ---------------------------------
step "Script translations (free${PRO:+ + pro})"
if php bin/check-script-translations.php && { [ -z "$PRO" ] || php bin/check-script-translations.php "$PRO"; }; then
    ok "script translations resolve"
else
    fail "script translation files do not resolve (run bin/check-script-translations.php <dir> --fix)"
    FAILED_GATES+=("script-translations")
fi

# --- Gate 3d: .pot matches the code ----------------------------------------
step "Translation template fresh (free${PRO:+ + pro})"
if php bin/check-pot-fresh.php && { [ -z "$PRO" ] || php bin/check-pot-fresh.php "$PRO"; }; then
    ok ".pot matches the code"
else
    fail ".pot is stale (run npx grunt makepot, then commit languages/*.pot)"
    FAILED_GATES+=("pot-fresh")
fi

# --- Gate 4: PHPUnit combo (free+pro integration) ------------------------
if [ "$DO_COMBO" -eq 1 ]; then
    step "PHPUnit combo (free+pro integration)"
    COMBO_OUT=$(composer test:docker 2>&1)
    COMBO=$(echo "$COMBO_OUT" | grep -E "^Tests: " | tail -1)
    # PHPUnit elides "Failures:" from the summary line when failures = 0, so
    # the marker line is the canonical signal. With any errors it prints
    # "ERRORS!" instead of "FAILURES!", so both count: a run with errors once
    # passed this gate as "clean".
    if [ -z "$COMBO" ]; then
        # No "Tests:" line means the run never finished (killed, OOM, boot
        # fatal). That is a failure, never a pass with nothing to show.
        FAILED_GATES+=("phpunit-combo: no result line (run did not finish)")
        fail "PHPUnit combo did not finish"
        echo "$COMBO_OUT" | tail -5
    elif echo "$COMBO_OUT" | grep -qE "^(FAILURES|ERRORS)!"; then
        FAIL_LINE=$(echo "$COMBO" | grep -oE '(Errors|Failures): [0-9]+' | paste -sd ' ' -)
        FAILED_GATES+=("phpunit-combo: ${FAIL_LINE:-failures detected}")
        warn "PHPUnit combo failed — $COMBO"
    else
        ok "PHPUnit combo clean — $COMBO"
    fi
fi

# --- Gate 4b: runtime coverage + regression proof (host test library) -----
# Both need the WordPress test library on the host (WP_TESTS_DIR). Without it
# they did NOT run: say so plainly rather than pass quietly. CI runs both.
step "Runtime coverage and new-test proof"
if [ -n "${WP_TESTS_DIR:-}" ] && [ -f "${WP_TESTS_DIR}/includes/functions.php" ]; then
    COV_DIR=$(mktemp -d)
    JETONOMY_COVERAGE_OUT="$COV_DIR/phpunit.json" JETONOMY_TEST_SKIP_PRO=1 php vendor/bin/phpunit \
        --testsuite=unit,integration,security,error-paths,concurrency >/dev/null 2>&1
    if php bin/qa-runtime-coverage.php --runtime="$COV_DIR/phpunit.json"; then
        ok "runtime coverage: must-cover reached, no stale tests, baseline not grown"
    else
        fail "runtime coverage gate"
        FAILED_GATES+=("runtime-coverage")
    fi
    rm -rf "${COV_DIR:?}"
    if php bin/check-new-tests-fail-on-base.php; then
        ok "every new regression test fails on the base branch"
    else
        fail "a new test passes on the old code (or could not run)"
        FAILED_GATES+=("new-tests-fail-on-base")
    fi
else
    warn "NOT RUN: set WP_TESTS_DIR to the host WordPress test library to run these locally (CI always runs them)"
fi

# --- Gate 5: browser smoke (optional) -----------------------------------
if [ "$DO_BROWSER" -eq 1 ]; then
    step "Playwright browser smoke"
    if [ -f tools/agent-smoke-runbook.md ] || [ -f docs/AGENT_SMOKE_RUNBOOK.md ]; then
        warn "Browser smoke runs through MCP — invoke /jetonomy-smoke separately, then re-run this script"
    else
        warn "no browser smoke runbook found; skipping"
    fi
fi

# --- Summary -----------------------------------------------------------
# The live suites against the site this checkout sits in. They need a
# seeded site, which a Local install already is; CI runs them on a fresh one.
SITE="$(cd "$ROOT/../../.." && pwd)"
if command -v wp >/dev/null 2>&1 && [ -f "$SITE/wp-load.php" ] && wp core is-installed --path="$SITE" >/dev/null 2>&1; then
    if [ -f "$SITE/.maintenance" ]; then
        warn "$SITE/.maintenance exists: the site answers 503 and loopback checks fail; remove it if no update is running"
    fi
    step "Live action checks (wp jetonomy qa-actions)"
    if QA_OUT=$(wp jetonomy qa-actions --path="$SITE" 2>&1); then
        ok "$(echo "$QA_OUT" | tail -1)"
    else
        echo "$QA_OUT" | grep -E "FAIL" | head -10
        fail "qa-actions has failures"
        FAILED_GATES+=("qa-actions")
    fi
    step "Discovery checks (wp jetonomy qa)"
    if QA_OUT=$(wp jetonomy qa --path="$SITE" 2>&1); then
        ok "$(echo "$QA_OUT" | grep TOTAL)"
    else
        echo "$QA_OUT" | grep -E "FAIL" | head -10
        fail "wp jetonomy qa has failures"
        FAILED_GATES+=("jetonomy-qa")
    fi
else
    warn "NOT RUN: live suites need wp-cli and the WordPress site this plugin sits in ($SITE)"
fi

CORE_FIRST="$HOME/.claude/skills/wp-plugin-development/scripts/core-first-check.php"
if [ -f "$CORE_FIRST" ]; then
    step "Core-first (free + pro)"
    if php "$CORE_FIRST" "$ROOT" >/dev/null && { [ -z "$PRO" ] || php "$CORE_FIRST" "$PRO" >/dev/null; }; then
        ok "core-first clean (allowlist: .core-first-allow)"
    else
        php "$CORE_FIRST" "$ROOT" | grep CF; [ -n "$PRO" ] && php "$CORE_FIRST" "$PRO" | grep CF
        fail "core-first findings"
        FAILED_GATES+=("core-first")
    fi
fi

step "Summary"
if [ ${#FAILED_GATES[@]} -eq 0 ]; then
    ok "All blocking gates passed. Safe to push."
    exit 0
else
    fail "Blocking gates failed: ${FAILED_GATES[*]}"
    fail "Fix and rerun before pushing."
    exit 1
fi
