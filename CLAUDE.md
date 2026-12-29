# Jetonomy - WordPress Forum Plugin

> **READ FIRST:** [`audit/manifest.json`](audit/manifest.json) is the canonical inventory — 89 REST routes (122 method-endpoints; the count INCLUDES the /jetonomy/v1 index route, 88 without it - do not cite the length of the manifest's endpoints array, which holds 94 entries for 88 unique paths), 46 AJAX handlers, 317 hooks fired (134 actions, 183 filters), 23 tables, 22 capabilities (2.0.2 retired jetonomy_create_spaces), 8 blocks, 8 shortcodes, 16 WP-CLI command groups (15 subject roots + the bare `wp jetonomy` utility set), 19 cron hooks, 15 admin pages. Counts reconciled against `audit/manifest.json` and the live site on 2026-10-31 for 2.0.7 and enforced by `bin/check-manifest-fresh.php`; if you change any of these surfaces, update this line in the same commit — a stale count here is worse than none, because it is the first thing every session reads. Check it before adding any function, hook, route, or helper. Refresh via `/wp-plugin-onboard --refresh` after non-trivial changes; read the `generated.*` deltas for what each release actually changed. **`manifest_refresh: agent-enumeration-only`** — do NOT let the deterministic generator (`write-manifest.mjs`) overwrite `audit/manifest.json` on this plugin. Verified 2026-09-08: it zeroed `wp_cli` (16 to 0) and `capabilities` (23 to 0), cut `ajax` 44 to 15 and `cron` 7 to 2, dropped the `where` provenance from every hook, and pulled Pro's `jt_pro_*` tables into free's table list. Refresh by verified enumeration against source instead, and diff any generator run against the committed manifest before keeping a byte of it.

### Where things live (this repo is PUBLIC)

`vapvarun/jetonomy` is public; `vapvarun/jetonomy-pro` is private. **Internal audits and planning live in Pro** — not because they are secret, but because a public repo should carry what a customer or contributor needs, not our working notes. Nothing was deleted; it moved.

| Need | Where |
|---|---|
| Canonical inventory, coverage data, graph viewer | **free** `audit/manifest.json`, `audit/qa-runtime-baseline.json`, `audit/graph.html` |
| Build + QA tooling | **free** `bin/` |
| Customer + developer docs | **free** `docs/website/`, `docs/architecture/`, `docs/developer/`, `ARCHITECTURE.md`, `DESIGN-SYSTEM.md`, `CONTRIBUTING.md` |
| Engineering standards | **free** `docs/standards/` |
| Full audits, feature/gap analyses, wppqa baselines, UX punchlists, expectation records | **pro** `../jetonomy-pro/audit/free/` |
| Implementation plans | **pro** `../jetonomy-pro/docs/plans/free/` |

The manifest deliberately stays in free: the release build and its gates read it (`build-release.sh`, `check-manifest-fresh.php`, `qa-runtime-coverage.php`, `audit-wiring.php`), and a public repo's build must not depend on a private one. Pro's build excludes `audit/` and `docs/` from its zip, so nothing internal ships to customers either.

Interactive graph: `cd audit && python3 -m http.server 8765`, then <http://localhost:8765/graph.html>.
End-to-end customer flows: runnable PHP scenarios in `includes/cli/scenarios/`, plus the pre-release smoke runbook (`/wp-plugin-smoke`, which superseded the per-plugin `/jetonomy-smoke` skill in 1.9.4).

## Stability & Manifest-First Rules (enforced)

Jetonomy free + pro run on many live sites. Treat every change as production. Be
extra careful; never fix blindly.

1. **Manifest is the starting point.** Before adding ANY function, hook, REST
   route, or helper, check `audit/manifest.json` (and the Pro manifest for
   cross-plugin work) to confirm one does not already exist. Reuse the existing
   helper instead of writing a parallel one. The manifest exists so free and pro
   do not grow duplicate/similar functions.
2. **Keep the manifest in sync.** When you add a hook / endpoint / listener,
   update the manifest in the same change (a targeted manual delta is fine —
   `hooks_fired` in free, `free_filters_hooked` in pro). A full
   `/wp-plugin-onboard --refresh` reconciles at release.
3. **No duplicate code, no dead code.** If the same logic appears twice,
   consolidate to one implementation (PHP helper, or a shared JS lib such as
   `assets/js/lib/custom-fields.js` → `window.jetonomyCollectCustomFields`).
   Don't leave unreachable fallback branches behind once a guard makes them moot.
4. **Verify root cause, then fix.** Reproduce first (code or browser). Bug
   reports can be wrong — a 400/40x may be intended behaviour (e.g. accept-reply
   is Q&A-only). Don't "fix" a correct guard.
5. **Local CI before declaring done** (not just the pre-commit hook):
   - `php bin/audit-rest-routes.php includes/` and `... ../jetonomy-pro/includes/` → both OK
   - `wp jetonomy qa-actions` → all green (zero FAIL lines; it fails on its own when a phase runs no checks, so no total is recorded anywhere to go stale)
   - free+pro boot smoke (`../jetonomy-pro/tools/smoke-test.php`)
   - browser-verify every frontend/template change (incl. 390px mobile)
6. **Checks change with the plugin, or they fail.** A check that no longer matches the code reports green while proving nothing, which is worse than no check. `bin/local-ci.sh` and CI enforce it:
   - `php bin/check-manifest-fresh.php` (pre-commit): the manifest and this file's counts match the code; `wp eval-file` adds live REST methods.
   - `bin/qa-runtime-coverage.php` (with `WP_TESTS_DIR`): what the suite actually reached. A request to a route that no longer exists fails (mark a deliberate one `@expects-no-route`), every write or membership/moderation route must be reached, and `audit/qa-runtime-baseline.json` only shrinks.
   - `php bin/check-new-tests-fail-on-base.php`: a test added with a fix must fail on the code before it; mark coverage of behaviour that already worked `@covers-existing`.
   - `wp jetonomy qa-actions` Phase 5 walks refusal paths (RF1-RF10); a phase that runs no checks fails the run.
   - `wp jetonomy qa` (discovery: rewrite rules, notification keys, Pro extension routes, settings) runs in CI and `bin/local-ci.sh`. A red row is never "pre-existing": fix the code or the check in the same batch.
   - `php bin/check-runbook-fresh.php`: each smoke-runbook journey names the files it covers (`**Covers:**`, Pro files as `pro:path`) and the commits it last passed a browser walk at (`**Verified:** <sha> pro:<sha>`); a release build fails while any is stale. Comment-only and whitespace-only edits to PHP and JS do not make a journey stale; every push reports the stale list in the CI summary so walks happen per batch. `bin/test-check-runbook-fresh.sh` proves it.
   - `php bin/check-journey-coverage.php`: every shipped Free and Pro file is in some journey's Covers (or exempt with a reason in `docs/qa/journey-exempt.txt`); a release build fails while any is not. Run it from a git clone with the `jetonomy-pro` clone as a sibling: it needs `git ls-files`, `bin/` is not in a `git archive` or release zip, and without the sibling it checks Free only.
   - `php bin/check-journey-depth.php`: every journey has a **Checks:** list (one line per action: `@role #surface +state !refuse card:<id>`), every C/E journey refuses something and walks two roles, every `audit/escapes.json` card has a check, and every stamp is backed by `docs/qa/walks/<id>.json` with every check passed and no `proposed_checks` left. `bin/test-check-journey-depth.sh` proves each rule can fail. `--structure` checks everything except walk records; pre-commit (when the runbook, qa-config or escapes change) and every CI push run it, so a broken check never hides behind release-time walk noise.
   - `bin/self-qa.sh` is the one command for both: it lists what to walk, and `--stamp <id>...` records a walk, refusing any journey whose walk record is not at the current commits with every check passed. Self-QA through it is mandatory before every release, on the realistic community from `bin/seed-demo-community.php`, never on throwaway fixtures.
   - `bin/control-contrast-crawler.js` (run by hand after any CSS or markup change to a control; not a gate): measures every Jetonomy control's edge, fill, focus ring and text in default, hover, focus-visible and active, light and dark, 1280 and 390, with menus and modals opened. Seed with `bin/seed-demo-community.php`, `bin/seed-qa-content.php` and `bin/seed-qa-pages.php`, then in the Playwright MCP run `browser_run_code_unsafe` with `filename` set to the file, and `async (page) => page.context().jtcCrawl(await page.context().newPage(), { set: 'front', base: 'http://your-site.local' })` (again with `set: 'admin'`). `violationCount` must be 0; `table` names the winning rule for each failure.

## Build Rule (enforced)

**Every release zip must be produced by `bin/build-release.sh`.** No exceptions.

- Why: on 1.3.5 a stale Desktop zip (built before the critical bootstrap fix was committed) reached the GitHub release and took a customer's live site down. The release agent trusted "zip already exists" instead of rebuilding.
- What the script guarantees, in order:
  1. **Step 0 - asset regen.** Auto-runs `grunt build` (after a one-time `npm install`) so every release zip ships with fresh `.min.css`, `.min.js`, RTL CSS, and `.pot`. Closes the "stale .min" gap that almost shipped in 1.3.8 (newly added source files had no minified counterpart).
  2. Clean-tree gate (`--allow-dirty` only for local dev). Ignores grunt-regenerated paths so Step 0's deterministic output doesn't trip the gate.
  3. Version triangulation - Version header, constant, and readme Stable tag must match.
  4. Production composer install in staging (`--no-dev --optimize-autoloader`).
  5. Required-files sanity check.
  5b. **Source/min pairing assertion** - every `assets/css/*.css` (non-RTL, non-min) must have a `*.min.css` in staging; same for JS. Fails with the missing list.
  5c. **Top-level cruft check** - rejects `verify-*.png`, `.playwright-mcp/`, `.distignore`, `.wp-env.json`, `phpstan-*.dist`, `*.log`, empty `build/` from leaking past EXCLUDES. Tonight's pro 1.3.8 zip had ~1.1 MB of these files; this gate would have failed the build before tagging.
  6. `php -l` on every staged PHP file.
  7. **WP-stub smoke test** - boots the plugin through `plugins_loaded` + `init` in a minimal WP stub (`tools/wp-stubs.php` + `tools/smoke-test.php`), catching load-time fatals like the 1.3.5 `Jetonomy\table()` bug.
  7b. **Browser smoke gate** - the smoke skill writes `.last-smoke-pass-free.json`; the script triages by `origin`, only `from`-origin failures or debug-log entries block. `for`-origin entries (test harness, theme, OS) stay informational.
  8. Zip → re-extract to scratch → re-run WP-stub smoke (catches zip corruption).
- Never attach a pre-existing zip to a release. Always rebuild from the tagged commit.
- Pro: `bin/build-release.sh` additionally enforces the lockstep rule - fails if Pro's version doesn't match free's. Pro does not have the browser smoke gate (uses the COMBO smoke skill for verification before tagging instead).

## REST Mutation Auth Gate (manual until CI lands)

**Every mutation route MUST use `\Jetonomy\API\REST_Auth::auth_mutation()` or `auth_public_write()`.** No raw `is_user_logged_in`, `current_user_can`, closures, or class methods as `permission_callback` on mutation routes. The audit script verifies this.

**Pro extensions** must NOT reference `REST_Auth::auth_mutation()` directly at route registration (the eager static call fatals the whole REST API if free's class isn't loaded yet — Basecamp 9953887096). They use the lazy base-class wrapper `Jetonomy_Pro\Extension::rest_auth_mutation( $caps )`, which resolves `REST_Auth` at request time behind `class_exists()` and fails closed. `bin/audit-rest-routes.php` accepts `rest_auth_mutation` as an approved callback.

```
php bin/audit-rest-routes.php includes/                  # free
php bin/audit-rest-routes.php ../jetonomy-pro/includes/  # pro
```

Both must report `OK (no mutation routes missing REST_Auth)` before merging to `1.4.3`. Allowlist (signature-validated webhooks) lives in `bin/audit-rest-routes.php`. Run before tagging — the script ships with the repo so a local clone + `php` is enough; no GitHub Actions hook yet because `.github/workflows/ci.yml` edits are gated by an org-wide hook. Add the step to CI once the security-scan exemption process is sorted.

## Pre-Commit Rule (enforced)

**Every commit is locally gated by `.githooks/pre-commit`.** The hook runs PHPStan on the full tree (honours the baseline) and WPCS on staged PHP files before the commit lands. Failures block the commit so red X's never reach the public history.

- Install: `composer install` auto-configures it via `post-install-cmd` (sets `core.hooksPath .githooks`). For existing clones, `composer run hooks:install` does the same.
- Skip (emergencies only): `git commit --no-verify` - but fix it in the next commit.
- Target latency: under 30 seconds. If the hook gets slower, split the check or move it to pre-push.

## Release Rule (enforced)

**Free and Pro always ship with the same `x.y.z` version number.** No exceptions.

- Every release bumps `jetonomy` AND `jetonomy-pro` together, even if one side has no user-facing changes - the side with no changes gets a "Compatibility: Aligned with Jetonomy x.y.z" entry in its readme.
- `JETONOMY_VERSION`, `jetonomy.php` `Version:` header, and `readme.txt` `Stable tag:` must all match the corresponding Pro constants and headers.
- CI fails fast if the two versions drift.
- Rationale: pairing simplifies support ("what version are you on?"), EDD updater routing, and the release checklist - no cognitive load deciding which plugins need which bump.

## Feature Acceptance Rules (enforced for every release)

Five rules hard-gate every new feature. They live as memory entries (`feedback_rest_first_and_rtl_ready.md`, `feedback_frontend_rest_only_backend_ajax_ok.md`, `feedback_readme_txt_customer_facing.md`, `feedback_no_settings_per_customer_request.md`) so Claude carries them across sessions:

1. **REST-first, full CRUD, with documented contract.** Every read AND every mutation is reachable via a `jetonomy/v1/*` endpoint with documented route / method / payload / response / permission_callback. Reuse an existing controller when possible; only add a new one when no endpoint can carry the operation. AJAX-only or form-post-only paths are bugs.
2. **Frontend REST-only, backend AJAX is acceptable.** Customer-facing surfaces (frontend templates, blocks, app) call REST. wp-admin tooling can keep AJAX where it already exists. The two reasons: customer perf (`admin-ajax.php` triggers full admin bootstrap, defeats caching plugins, kills HTTP/2 multiplexing) and the upcoming app needs REST anyway. Don't refactor working admin AJAX for uniformity; do migrate any `wp_ajax_*` handler called from frontend JS.
3. **A setting must earn its place on general usability - never on "a customer asked".**
   A per-customer checkbox is permanent surface: rendered, sanitized, read at
   every consumer, documented, translated, QA'd, and read past by every other
   owner forever. Ten such requests produce a settings screen nobody can
   navigate. Before adding an option, reach for a mechanism that already exists
   - a capability in the Permissions tab, a `filter()` the asking site can
   override for itself, or a sensible non-configurable default. Add a stored
   option ONLY when it is a site-wide policy decision that no capability or
   filter can express AND most owners would want to make it. "Would the typical
   community owner want to decide this?" is the test; "who asked for it" is not.

   Two 1.9.3 settings failed this test and were removed in the 1.9.3 re-cut:
   `lock_member_names` (built for one presales request, contradicting the
   product's own model that members self-manage their profile), and the wp-admin
   half of `allow_space_admin_purge` (which second-guessed the
   `jetonomy_manage_spaces` capability the owner had already granted, and whose
   only effect was to hide the action from a role they had deliberately
   promoted). Both were also **read but never written** by `sanitize_settings()`,
   so neither checkbox could ever be switched on - the class of bug this rule
   prevents by not creating the surface in the first place.

4. **A QA card is an entry point, not the task.**
   A card names a symptom on one screen; the job is the defect behind it and
   every other surface that shares it. Fixing exactly what the card describes is
   how the same bug bounces three times. The 1.9.3 "Space Delete dialog box UI
   issue" card is the worked example: the reported symptom was a blank dialog,
   the actual defect was a missing token-layer dependency that four separate
   enqueues could each forget, and behind THAT sat a purge that reported success
   while deleting nothing, plus two settings that could never save. Audit the
   whole class - grep every sibling call site, check free AND pro, check all
   three entry points (frontend, backend, API) - then fix them together and add
   the regression test that would have caught it.

5. **RTL ready out of the gate.** Every new template / partial / block ships with RTL parity from the first commit. Use logical CSS properties (`margin-inline-start`, `padding-inline-end`, `inset-inline-end`, `text-align: start`) so the browser flips for free. Hand-tuned `[dir="rtl"]` overrides only for genuinely asymmetric values. `grunt rtlcss` auto-generates `*-rtl.css` but visual verification under `<html dir="rtl">` is required before marking done.

Two further rules apply to every release:

- **readme.txt is customer-facing**, not developer notes. Lead with what's new and what's fixed, in plain English. Internal commits/refactors stay in git history and PR descriptions.
- **Release zip is verified by the build, not by hand.** `bin/build-release.sh` runs `grunt build` (Step 0), asserts every CSS/JS source has a `.min` pair (Step 5b), and rejects any top-level dev cruft (Step 5c). Manual extract-and-eyeball is the wrong model.

## Release Notes Style

See **`~/.claude/CLAUDE.md` -> "Release Notes Style (ALL plugins & themes)"** for the canonical format spec. Same WooCommerce-style action-prefix rules apply to this plugin's `readme.txt` and GitHub release body. This plugin is the reference implementation — open `readme.txt` for the exact pattern.

## Quick Reference
- **Type**: WordPress Plugin (forum, Q&A, ideas, social feed)
- **PHP**: 8.1+ required
- **WP**: 6.7+ required
- **Namespace**: `Jetonomy\`
- **Table prefix**: `jt_` (23 custom tables)
- **REST API**: `jetonomy/v1` (89 REST routes, 122 method-endpoints, 23 controllers; 148 routes with Pro)

## Architecture
- **Database**: Custom MySQL tables via `dbDelta()` - NOT WordPress CPTs
- **Models**: `includes/models/` - all extend abstract `Model` class
- **Permissions**: 3-layer system (WP Caps → Space Roles → Trust Levels)
- **API**: `includes/api/` - all extend `Base_Controller` → `WP_REST_Controller`
- **Frontend**: PHP templates + WP Interactivity API + CSS Custom Properties
- **Adapters**: Universal adapter pattern for membership, search, real-time, email

## Key Files
| Path | Purpose |
|---|---|
| `jetonomy.php` | Main plugin file, constants, bootstrap |
| `includes/class-jetonomy.php` | Singleton, activation, dependency loading |
| `includes/class-router.php` | URL rewrite rules for /community/* |
| `includes/class-template-loader.php` | Template resolution with theme overrides |
| `includes/db/class-schema.php` | All 23 table definitions |
| `includes/db/class-migrator.php` | Version-based schema migrations |
| `includes/models/` | 22 model classes (Category, Space, Post, Reply, Vote, etc.) |
| `includes/permissions/class-permission-engine.php` | 3-layer permission resolver |
| `includes/trust/` | Trust levels (0-5), reputation calculator, auto-evaluator |
| `includes/api/` | 23 REST API controller classes (89 REST routes) |
| `includes/adapters/` | 4 interfaces (membership, email, search, AI) + Adapter_Registry and the WP Roles, wp_mail, MemberPress, PMPro and Ollama adapters. Pro registers the rest (WooCommerce, RCP, LearnDash, Tutor). |
| `includes/notifications/class-notifier.php` | Event-driven notification dispatcher |
| `includes/import/` | bbPress + wpForo import tools |
| `templates/` | 23 views + 17 partials (theme-overridable) |
| `assets/css/jetonomy-tokens.css` | The `--jt-*` token layer (`:root` + dark). Dependency of BOTH `jetonomy` and `jetonomy-blocks` |
| `assets/css/jetonomy.css` | Theme-adaptive CSS for the community app (consumes the tokens; declares none) |
| `assets/js/view.js` | Interactivity API store (voting, sorting, polling) |

## Documentation
- **Implementation Plans**: `../jetonomy-pro/docs/plans/free/` — moved to Pro (private) so the public repo carries customer/developer docs, not working notes. Only future / unshipped plans are kept; shipped ones are pruned each release.
- **Standards**: `docs/standards/` — normative engineering standards every change must honour (canonical sources in `~/.claude/workflows/`).
  - `frontend-interactivity.md` — **Frontend Interactivity & Client-Side Navigation Standard** (WP Interactivity API router, declarative regions, `jetonomy:navigated` re-init, no per-route/inline scripts, restFetch, verify-after-client-nav). Jetonomy is the reference implementation. Any new interactive frontend surface MUST pass its Section 5 checklist before release.
  - `background-jobs.md` — **Background-Jobs Standard** (lazy-on-read first, AS-first with WP-Cron fallback, schedule on `action_scheduler_init` not `plugins_loaded`, one group per plugin, no idle polling, clear both schedulers on deactivate except `Queue::KEEP_ON_DEACTIVATE`, whose rows a foreign runner fails while the plugin is off and `Queue::recover_kept_jobs()` re-queues after the next activation or version change, within 7 days). `includes/class-cron.php` is the reference. **One scheduling entry point for Free and Pro: `\Jetonomy\Queue`** (Pro keeps no scheduler; recurring jobs register through `Queue::recurring()` / the `jetonomy_recurring_jobs` filter). Job args are ids and small ints under 191 characters; big lists are cursor jobs (object id + last id) that chain only while more rows remain; `unique` (hook, group and args on the bundled Action Scheduler 4.0) through `Queue::at()` / `async_once()`, which still queue a copy when only a running one blocks the insert; retries carry the attempt in args and stop at 3; retired hooks are cancelled once in a versioned migration (Free) or the Pro upgrade block, never by leftover code paths. Section 9 is the job register (the one list; `bin/check-manifest-fresh.php` ties the manifest's cron list to its Free rows): update it in the same commit as any job change. Known gap: no cron-health Tools note yet (standard §4). Any new job MUST pass its Section 6 checklist.
  - `datetime-timezone.md` — **Date/Time & Timezone Standard** (store UTC, interpret + display in the **site** timezone via `wp_timezone()` / `get_date_from_gmt()`, never the server or browser clock; naive scheduler values are site-local, offsets honoured, date-only resets with a `!`-format). Reference: `sanitize_backdate()` + the scheduled-posts path. Any new date/time surface MUST pass its Section 5 checklist before release.
  - `host-theme-color-adoption.md` — **Host-Theme Color Adoption Standard** (the plugin reads native to the active theme by chaining `--jt-accent` through the theme's own brand token → WP `primary`/`accent` preset slugs → neutral default; verified token map for BuddyX/Reign/BuddyNext + Astra/Kadence/Blocksy/GeneratePress; clean default + one-field owner override for themes exposing no recognizable brand token; never auto-adopt numbered/decorative slugs). Reference: the `:root` block in `jetonomy-tokens.css`. (1.8.0: the `inherit_colors` setting is GONE - it defaulted to checked and made `palette_tokens()` return empty, so an owner who picked an accent had it silently discarded. Adoption is now unconditional; the accent field is the single override, with its `#0073aa` default acting as the "not set" sentinel.) Any new frontend surface or plugin adopting host colors MUST pass its Section checklist.

## URL Structure
```
/community/                     → Home
/community/category/:slug/      → Category
/community/s/:slug/             → Space (topic listing)
/community/s/:slug/t/:slug/     → Single post + replies
/community/s/:slug/new/         → New post in space
/community/s/:slug/members/     → Space members
/community/s/:slug/roadmap/     → Space roadmap (ideas)
/community/u/:login/            → User profile
/community/u/:login/edit/       → Edit profile
/community/tag/:slug/           → Tag view
/community/search/              → Search
/community/leaderboard/         → Leaderboard
/community/notifications/       → Notifications
/community/mod/                 → Moderation (admin)
/community/invite/:code/        → Invite link landing page
/community/messages/            → Private messages (Pro)
/community/messages/:id/        → Conversation thread (Pro)
```

## Database Tables (23)
AccessRules, ActivityLog, Attachments, BlockedUsers, Bookmarks, Categories, Flags, ImportMap, InviteLinks, JoinRequests, Notifications, PostTags, Posts, ReadStatus, Replies, Restrictions, Revisions, SpaceMembers, Spaces, Subscriptions, Tags, UserProfiles, Votes

Derived from `CREATE TABLE` in `includes/db/class-schema.php` on 2026-08-20 and matches `audit/manifest.json`. `ImportMap` (`jt_import_map`) was added in 2.0.0 so importers identify their own rows by source key instead of by slug. The pre-1.9.4 version of this list named SpaceTags, SpaceTagMap and UserInterests, none of which exist, and omitted Bookmarks, BlockedUsers and Attachments, all of which do.

## CLI Module (shipped 2026-04-11)

Journey-based CLI architecture for headless testing + automation. Every user/admin action is driveable from the terminal AND unit-testable via PHPUnit.

```
wp jetonomy <subject> <subcommand>       # 14 free command roots
wp jetonomy-pro <subject> <subcommand>   # 15 Pro command roots
wp jetonomy qa-actions                   # full action smoke, 4 phases (total in docs/qa/qa-config.json)
wp jetonomy scenario run <name>          # 5 bundled end-to-end scenarios
```

**Key files:**
- `includes/cli/class-journey-result.php` - shared DTO (ok/fail/from_wp_error)
- `includes/cli/class-cli-dispatcher.php` - registers 14 free command slugs
- `includes/cli/journeys/` - 8 journey classes (pure PHP, no WP_CLI coupling)
- `includes/cli/commands/` - 14 command classes (thin WP_CLI wrappers extending Base_Command)
- `includes/cli/scenarios/` - Scenario_Runner + 5 bundled scenarios
- `includes/qa/class-journey-tests.php` - Phase 4 of qa-actions, smoke-tests every journey
- `tests/unit/cli/journeys/` - 8 journey unit test files
- `tests/unit/cli/scenarios/ScenarioRunnerTest.php` - 11 scenario runner tests
- `tests/pro/cli/journeys/` - 14 Pro journey unit test files (in free plugin's tests/pro/ dir)
- `tests/pro/` - Pro proofs live in Free's suite and call `markTestSkipped()` when Jetonomy Pro is not loaded, so they never run in Free's public CI; `bin/local-ci.sh` gate "Queue proofs (no skips)" runs the Queue proofs, Free and Pro, in wp-env with Pro mapped and fails on any skip. Queue rules that Free owns are proved Free-side in `tests/unit/QueueTest.php` and `DueJobsRearmTest.php`. The test bootstrap forces Action Scheduler's DBStore (a fresh test DB would otherwise get the HybridStore, whose unique insert behaves differently from live sites).

**Pro CLI (in jetonomy-pro plugin):**
- `jetonomy-pro/includes/cli/class-pro-cli-dispatcher.php` - 15 Pro command slugs
- `jetonomy-pro/includes/cli/journeys/` - 14 journey classes (one per extension)
- `jetonomy-pro/includes/cli/commands/` - 15 command classes
- Pro CLI loads via `Jetonomy_Pro::maybe_load_cli()` - guarded by `is_dir()` for dist safety

**Test commands:**
```bash
composer test              # PHPUnit (free + pro combo)
composer test:free         # PHPUnit free-only (JETONOMY_TEST_SKIP_PRO=1)
composer test:combo        # PHPUnit with Pro loaded
composer test:pro          # PHPUnit Pro suite
composer test:unit         # PHPUnit unit suite only
composer test:docker:unit  # Unit suite inside wp-env (pinned WP + PHP; the honest signal
                           # when the host DB is already seeded - a clean DB has caught
                           # bugs the host run reported green)
composer test:docker:start # Bring wp-env up   (test:docker:stop tears it down)
```

To run the Docker suite against a specific theme (e.g. Reign or BuddyX for a
theme-integration pass), add it in a local `.wp-env.override.json` rather than
`.wp-env.json`, then `npx wp-env start --update`. The override is gitignored on
purpose: those theme paths only resolve on a machine that has the theme checked
out beside the plugin, so committing them breaks `wp-env start` for everyone else.

## Testing strategy

The browser-level Playwright usability suite was retired because it surfaced zero product UX bugs and primarily exposed test-infrastructure drift.

**One narrow exception, added deliberately:** `tests/browser/admin-tables.spec.js`
(`npm run test:admin-tables`) asserts that no admin list table has a laid-out cell
with zero width at 390px. This exists because that bug class is invisible to every
static gate - the markup comes from `WP_List_Table::display()` and the width is
decided by core CSS at layout time - and it had already shipped twice
(Basecamp 10212987797 Revisions, and the Activity screen, which this gate caught on
its first run). It is one file, one assertion, screens as data, no fixtures. If it
grows a helper directory or a second concern, the retired suite is growing back. The retirement is complete: the `composer test:usability` script and the `tests/usability/` tree (1.9 MB of leftover trace-viewer bundles and result JSON, no actual tests) are both gone as of the post-1.9.0 cleanup. Real UX validation runs through manual browser testing + Basecamp triage. The layers that actually find bugs:

1. **PHPUnit** - `composer test` (free + pro combo). Caught the `jt_notifications.object_type` schema bug that was silently breaking every Pro DM notification in prod.
2. **`wp jetonomy qa-actions`** - live-stack smoke checks across REST + Model + Pro + Journey layers. Runs in ~30s, surfaces config gaps.
3. **`wp jetonomy scenario run <name>`** - bundled end-to-end scenarios.

For release history, run `git log --oneline` or read `readme.txt`. For architectural context on a specific subsystem, check the manifest at `audit/manifest.json` first, then grep.

## Coding Patterns
- All data access via model classes - no raw SQL outside `includes/db/` (exception: Abilities execute callbacks for cross-table queries)
- Denormalized counters updated on write (reply_count, post_count, vote_score)
- Permission checks via `Permission_Engine::can($user_id, $action, $space_id)`
- Content stored as sanitized HTML (`wp_kses_post`), plain text copy for FULLTEXT search
- All external integrations via adapter interfaces
- Templates overridable via `theme/jetonomy/` directory
- Zero inline styles in templates (except truly dynamic values like kanban column colors)
- Trust level badges use `data-jt-tl` attribute selectors for background color
- Rewrite rules auto-flush on first load via deferred `init:99` callback (not during activation - rules aren't registered yet)
- Space settings save MERGES with existing JSON via `array_merge()` - never replaces entire settings column
- Activity logging via `Activity_Tracker` hooks - no direct `ActivityLog::log()` in controllers
- Demo data tracked in `jetonomy_demo_data` option for one-click cleanup
- Activity backfill runs automatically once via `jetonomy_activity_backfilled` flag
- Settings writes only via `\Jetonomy\Settings` (since 2.1.0): `sanitize()` is the form sanitizer, `write()` is what REST (`/admin/settings`) and `wp jetonomy config set` call. A new setting is a `schema()` entry plus its branch in `sanitize()` in the same commit; never `update_option( 'jetonomy_settings' )` with an unsanitized value
- Owner labels in strings (`jetonomy_label()`, `space_label()`, Pro `label()`): never right after this / new / my / all ("this %s", "New %s", "My %s", "All %s"). Gendered languages must agree that word with the noun, and the noun is whatever the owner renamed it to, so no translation can be right. Reword so the label is not needed ("here", "it") or follows a verb ("Create %s", "Browse %s"). Strings sharing a msgid share one translators note. `bin/check-terminology.php` fails on it (Pro runs it with `--root=<pro> --gendered-only`); a proper name (product, plugin) is marked `jt-terms-ok: <reason>` on the string line.
- Times: stored UTC, shown only through `\Jetonomy\date_label()` / `display_timezone()`; day keys via `date_label( time(), '', 'Y-m-d' )`, day ranges via `day_bounds_utc()`, report buckets via `display_time_sql()` (Pro uses these, never its own). No raw `wp_date()` / `date_i18n()` / `mysql2date()` / `get_date_from_gmt()`: `bin/time-standard-check.php` fails on them (self-test `bin/test-check-time-standard.sh`; escape = a `time-ok: <reason>` comment). Standard: `docs/standards/time.md`.
- Optional PHP extensions (mbstring beyond WP's polyfills, ctype, fileinfo, SimpleXML/libxml/dom, iconv, zip): guard every call in the same function body within 12 lines, or use `\Jetonomy\lower()` / `is_digits()`; `bin/check-never-fatal.php` runs the family gate `bin/lib/extension-guard-check.php` (identical copy of MediaVerse's; change the canonical file and copy it into each plugin) and refuses `setAccessible(`. Blind spots: calls through a variable or string, group-use aliases, a guard in a nested `if` that closed before the use. Scanned: the root *.php plus includes/, templates/, src/ (the gate's default list), and tests/ for setAccessible only. Unscanned: libs/, vendor/, bin/, tools/, build/, dist/, and any NEW top-level PHP folder until `bin/check-never-fatal.php` passes the full folder list to the gate (extra arguments replace the default; never edit the shared lib). Details: `docs/standards/developer-quality.md` section 6. Without mbstring `lower()` is ASCII-only ("élite" does not match "Élite"), by design
- Community sidebar widgets (since 2.1.0): one partial per widget under `templates/partials/sidebar/`, each fetching its own data so a switched-off widget costs nothing; `partials/sidebar.php` loops `jetonomy_sidebar_widgets()` (owner order from Settings > Appearance). A new widget = an id in `Settings::SIDEBAR_WIDGETS`, its partial, its literal hook names in the loop's map, and an admin row label
- Following (since 2.2.0): a category follow is ONE `jt_subscriptions` row (`object_type='category'`); a space is followed when the member subscribed to it, to its category, or to that category's parent. The single source is `Subscription::subscriber_where()` / `via_category_sql()` behind `is_subscribed()`, `warm_viewer_subscriptions()`, `count_subscribers()`, `get_subscribers()` and `followed_space_ids()`. Never write per-space rows for a category follow and never query `jt_subscriptions` for a space's followers anywhere else (Pro's digest calls `followed_space_ids()`).
- Space grid cards (since 2.1.0): one renderer, `jetonomy_render_space_grid()` (home, category, search; `$args` for highlight, excerpt_words, heading_level). Each card is an `<li>` whose title link is stretched over it (`.jt-space-card-link::after`); never wrap a card in an `<a>`, and give anything else interactive in it `position:relative; z-index:1`. Per-card data is warmed for the slice first (roles, bans, rules, follows) so a card runs no queries of its own.
- Community base slug/URL only via `\Jetonomy\base_slug()` / `\Jetonomy\base_url()` - never read `jetonomy_settings['base_slug']` inline or hardcode `/community/` (20 inline copies drifted; the admin Spaces list showed the wrong URL)
- Community route URLs only via `\Jetonomy\route_url( 'post', $space_slug, $post_slug )` (keys = `jetonomy_route` values; the one map of fixed English segments lives in `includes/functions.php`) - never concatenate `/s/`, `/t/`, `/u/`, `/tag/`, `/mod/`... onto `base_url()`. Segments are fixed, not translated or filterable; `Router::add_rewrite_rules()` holds the matching regexes, so change both together. Arguments go in verbatim - `rawurlencode()` at the call site where needed
- Boot hooks (since 2.1.0): `jetonomy_loaded` fires once at the end of `Jetonomy::init()` (plugins_loaded:10) with the main object; Pro's `jetonomy_pro_loaded` fires once at plugins_loaded:20 after the extensions load, only when Pro boots. Both are stable public API with one argument; keep them once-per-request (`did_action()` guard) and after boot. Plugin detection stays `defined( 'JETONOMY_VERSION' )` / `function_exists( 'jetonomy' )`
- Importers: ask `Importer::find_imported()` before creating and call `Importer::remember()` after - `jt_import_map` is the only "already imported" record, and every importer shares that one check (re-runs must add only what is missing)

## CSS Token Rules (enforced - mirrors BuddyNext pattern)

**Golden rule: never write a hardcoded px, hex, or font-family value in any CSS file.**

All values must reference `--jt-*` custom properties. If a token doesn't exist for the value you need, add it to the `:root` block in `assets/css/jetonomy-tokens.css` first.

### Where tokens are defined

**All `--jt-*` tokens live in `assets/css/jetonomy-tokens.css` (handle `jetonomy-tokens`), declared on `:root` ONLY.** Both `jetonomy` and `jetonomy-blocks` declare it as a dependency, so the token layer reaches every page either one renders on.

Two rules follow from that, and both are load-bearing (1.8.0):

- **Never declare tokens on `.jt-app`.** `:root` is `<html>`, an ancestor of everything, so adding `.jt-app` to the selector buys no reach — it only lets a nested `.jt-app` (every block root carries the class) *re-declare* the set instead of inheriting it. That is how the login block pinned itself to the light chain and rendered a white card on a dark page while the sidebar cards beside it were correct: they inherit, it re-declared.
- **Never give a component its own token namespace.** The blocks used to ship a parallel `--jtb-*` set so they would style correctly on pages where `jetonomy.css` is absent. It drifted: a shorter chain that never learned about BuddyX/Reign/Astra/Kadence/Blocksy/Neve, and its own third fallback blue. `jetonomy-tokens.css` exists precisely so a block can inherit the real tokens anywhere instead of copying them.

Tokens inherit from WP preset tokens so they auto-adapt to the active theme:

```css
/* Root tokens inherit from BuddyNext first, then WP theme.json, then hardcoded fallback.
   When BuddyNext is active, its TokenService injects --brand, --bg, --text-1 etc.
   Dark mode flows automatically - BuddyNext's [data-theme="dark"] overrides the
   underlying tokens, and --jt-* picks them up via the var() cascade. */
--jt-font:     var(--font-body, var(--wp--preset--font-family--body, inherit))
--jt-accent:   var(--brand, var(--wp--preset--color--primary, #0073aa))  /* full chain + #0073aa unset sentinel in jetonomy-tokens.css */
--jt-text:     var(--text-1, var(--wp--preset--color--contrast, #1a1a1a))
--jt-bg:       var(--bg, var(--wp--preset--color--base, #ffffff))
--jt-radius:   var(--r-md, var(--wp--custom--border-radius, 8px))
```

### Available token categories

| Category | Tokens |
|----------|--------|
| Typography | `--jt-font`, `--jt-font-heading`, `--jt-font-mono` |
| Accent | `--jt-accent`, `--jt-accent-hover`, `--jt-accent-light`, `--jt-accent-muted` |
| Text | `--jt-text`, `--jt-text-secondary`, `--jt-text-tertiary` |
| Background | `--jt-bg`, `--jt-bg-subtle`, `--jt-bg-muted`, `--jt-bg-hover` |
| Border | `--jt-border`, `--jt-border-strong` |
| Semantic | `--jt-success`, `--jt-success-light`, `--jt-warn`, `--jt-warn-light`, `--jt-danger`, `--jt-danger-light` |
| Text on tints / fills | `--jt-success-strong`, `--jt-warn-strong`, `--jt-danger-strong`, `--jt-accent-strong` (status text on its own `-light` tint, AA in both modes); `--jt-accent-fg` (text on `--jt-accent`); `--jt-danger-solid` + `--jt-danger-fg` (filled danger badges/buttons); `--jt-ink` (text on pastel trust-level fills). Never write `color: #fff` on a coloured fill. |
| Trust levels | `--jt-tl0` … `--jt-tl5` |
| Badge tiers | `--jt-badge-bronze`, `--jt-badge-silver`, `--jt-badge-gold` |
| Radius (one system, by role) | `--jt-radius-full` every button of every size, chips, pills, badges; `--jt-radius-lg` cards, panels, modals, composer; `--jt-radius` form controls (inputs read it explicitly so the theme cannot change them); `--jt-radius-sm` small inner marks (thumbnails, checkboxes). No literal px radii. |
| Motion | `--jt-ease`, `--jt-dur` |

### The color-mix fallback pattern

Derived color tokens use `color-mix()` for modern browsers with a hex fallback for older ones. Always write the hex fallback first, then override with `color-mix()` on the next line:

```css
/* Correct - hex fallback first, color-mix second, mixed toward the page background */
--jt-text-secondary: #4B5563;
--jt-text-secondary: color-mix(in srgb, var(--jt-text) 92%, var(--jt-bg));

/* Wrong - skipping the fallback */
--jt-text-secondary: color-mix(in srgb, var(--jt-text) 92%, var(--jt-bg));

/* Wrong - mixing text toward `transparent`. The theme's text colour is often
   already mid-grey, so fading it further dropped muted text to 3.2-3.9:1
   (2.0.1 presentation review). Mix toward --jt-bg and check 4.5:1 on the
   subtle/unread surfaces too. */
--jt-text-secondary: color-mix(in srgb, var(--jt-text) 70%, transparent);
```

### Dark mode rule

Dark surfaces adopt the host theme's dark palette (`--jt-page-bg`, then `--jt-bg` as its elevated step) - see `docs/standards/host-theme-color-adoption.md`. Any derived token (built with `var()`/`color-mix()`) must be re-declared in the `.jt-dark, [data-theme="dark"]` block too, or it keeps its light value.

Never write per-component dark selectors. Dark mode overrides only live in `.jt-dark, [data-theme="dark"]` in `jetonomy-tokens.css`, by reassigning the `--jt-*` root tokens. Individual components automatically get dark mode by using the tokens:

```css
/* Correct - uses tokens, dark mode is automatic */
.jt-card { background: var(--jt-bg); border: 1px solid var(--jt-border); }

/* Wrong - adds a separate dark selector per component */
.jt-dark .jt-card { background: #1e1e1e; }
```

### Spacing and font-size

There is no spacing scale yet (gap to fill in a future task). Until a `--jt-space-*` scale is added:
- Use `rem` units for font sizes, not `px`
- Prefer named spacing that references `--jt-radius` for radius values
- Do NOT add a `--jt-space-*` scale without updating this section

### What to do when adding new CSS

1. Pick the closest existing `--jt-*` token
2. If no token fits, add one to `:root` in `jetonomy-tokens.css` - inherit from `--wp--preset--*` if applicable. Never declare it on `.jt-app`, and never give a component its own namespace.
3. Never copy-paste hex or px values from designs - always map them to token names first
4. Test at 390px viewport width before committing

---

## Admin Architecture Rules (enforced)

**AJAX handlers live in `Jetonomy\Admin\Ajax\` - never in `Admin` class directly.**

| Rule | Detail |
|------|--------|
| `Admin` class max 750 lines | Render methods, menu, settings, assets only |
| New AJAX group → new handler | Create `includes/admin/ajax/class-{domain}-handler.php` |
| Handler max 400 lines | If exceeded, split the domain further |
| Autoloader entry required | Add `'Jetonomy\\Admin\\Ajax\\'` → `'includes/admin/ajax/'` (already in map) |
| No render logic in handlers | Render methods stay in `Admin`; handlers are AJAX-only |
| No AJAX in `Admin::__construct()` | `__construct()` only: `add_menu`, `register_settings`, `enqueue_assets`, and `new Ajax\*_Handler()` calls |

**Current handler map** (see `includes/admin/ajax/`):
- `Categories_Handler` - create/update/delete/reorder category AJAX
- `Spaces_Handler` - space + member + access-rule AJAX
- `Moderation_Handler` - approve/spam/trash content + resolve flag AJAX
- `Users_Handler` - ban/unban/trust-level/search-users AJAX
- `Import_Handler` - run/batch/progress import AJAX
- `Settings_Handler` - test-email/flush-rules AJAX
- `Content_Handler` - post/reply CRUD + bulk-action AJAX
- `Setup_Handler` - setup wizard AJAX
- `Demo_Seeder` - helper class (static seed/cleanup methods), NOT an AJAX handler; used by Setup_Handler

**Naming conventions:**
- Options: `jetonomy_*` prefix always
- User meta: `jetonomy_*` prefix always
- DB tables: `jt_*` prefix always (becomes `wp_jt_*` with WP prefix)
- Hook names: `jetonomy_*` prefix always - never rename existing hooks
- AJAX actions: `wp_ajax_jetonomy_*` - never rename existing actions
- Asset handles: `jetonomy` or `jetonomy-{variant}`

## Basecamp Board

- **Project ID**: `46596502`
- **Board ID**: `9706083020`
- **URL**: https://3.basecamp.com/5798509/buckets/46596502/card_tables/9706083020

| Column | ID |
|--------|----|
| Triage | `9706083021` |
| Not now | `9706083022` |
| Scope | `9706083326` |
| Figuring it out | `9706083023` |
| Bugs | `9706083723` |
| UI | `9706189351` |
| In progress | `9706083024` |
| In Testing | `9706083581` |
| Done | `9706083025` |

Handoff and resume point: in the private Pro repo, docs/plans/HANDOFF.md (app: docs/plans/app/HANDOFF.md).
