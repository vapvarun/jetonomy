# Wbcom Central Command contract (owner decisions, 23 Dec 2026)

How every Wbcom Collection plugin organises itself so the Wbcom Demo Installer can act as the central command, and how the AI assistant ("What are we building?") can set up, tune and demo any mix of plugins. It goes with the abilities standard (rules 1-19). The standard says HOW to register an ability; this contract says WHICH abilities every plugin offers and how the parts fit.

## 0. Admin only (owner, 2026-12-23)

Every ability in this contract, and every other ability a plugin registers, is for the site admin: setup, settings and management. Each requires the plugin's own admin capability (`required_capabilities`). Members and visitors use the plugin's screens and REST routes, never abilities. See abilities standard rule 20.

## 1. Who owns what

| Part | Owns | Never does |
|---|---|---|
| **Each plugin** (Free + Pro) | All of its features, settings, setup, and its own demo data, exposed as abilities | Rely on the installer to know its internals |
| **Wbcom Demo Installer** (central command) | Products screen (install, activate, licence), combinations gallery, the build plan and review, cross-plugin extras on top of each plugin's demo, finish and remove, the assistant panel | Write a plugin's tables, options or posts directly; copy a plugin's settings forms |
| **AI assistant** (inside the installer) | Turning plain words into calls to the same abilities; previews every write, applies on the admin's click | Anything the screens cannot do |

The installer finds plugins through the core Abilities API (`wp_get_abilities()`, one category per plugin), so a plugin joins the central command as soon as it ships this contract. No installer release is needed.

## 2. The same ability names in every plugin

`<slug>` is the product slug (`buddynext`, `learnomy`, `listora`, `wpss`, `eventonomy`, `jetonomy`, `mediaverse`, `mediashield`, `career-board`, `gamification`, `product-roadmap`, `kanbanomy`, `connectpress`, `ad-manager`, `helponomy`). Pro adds to Free's slug and category; it never registers its own.

| Ability | Kind | What it returns or does |
|---|---|---|
| `<slug>/describe` | read | Product name, one-line summary, version, Pro active, licence state. `does`: what visitors do, from a fixed list: learn, meet, hire, buy, sell, list, discuss, share, give-feedback, get-support, plan-work, advertise. `demo_kinds`: each content kind it can seed, with a label and default count. `settings_sections`: section ids and labels. `needs`: other plugins it requires. The combinations gallery and the AI read this; nothing about a plugin is hard-coded in the installer. |
| `<slug>/get-settings` | read | Plain-word `search`, optional `section`. Each option: id, label, description, `where` (admin screen path), value, default, type, choices. Secrets are masked. |
| `<slug>/update-settings` | write | `settings` {id: value}, `dry_run`. All or nothing; each value checked against its choices; returns old and new per id; the admin screen's capability; 400 in plain words. |
| `<slug>/get-setup-state` | read | `complete` true or false, plus each step (pages, permalinks, gateways, roles...) with done, what is missing, and where to fix it. |
| `<slug>/run-setup` | write | Creates the missing pages and roles and sets the defaults the wizard would set. `dry_run`; it never overwrites something the owner already set. |
| `<slug>/get-demo-state` | read | Whether demo content is present: counts per kind and the build id that made it. |
| `<slug>/seed-demo` | write | See section 3. |
| `<slug>/remove-demo` | destructive | `confirm: true` required. Removes only what `seed-demo` recorded. Never removes owner content. |

Then the product's own actions: list, get, create, update and delete for its main objects. Reads come first. All of them follow the standard: explicit annotations, full schemas, `public` set through one filter, one route through REST or the shared service.

## 3. Demo data: plugin base plus installer extras

**Each plugin seeds its own content.** It is realistic and ready to present, because a buyer judges the product by it.
- **Text:** real-sounding names, titles and bodies for the chosen business. No lorem ipsum, no "Test 1".
- **Images:** shipped inside the plugin (`assets/demo/`, webp). No downloads at run time (Picsum or Unsplash fail offline and on locked hosts).
- **Dates:** spread over the last 90 days and the next 60, so feeds, calendars and "minutes ago" look alive.
- **Amounts:** each kind has a sensible default (for example 6 courses, 12 events, 24 listings) and accepts a count.
- **The shared cast:** when the installer passes `people` (user ids of its sample members), the plugin uses them as authors, members, buyers and attendees. Activity then links up across plugins: the same person posts, enrols, books and reviews.

**seed-demo input:** `kinds` {kind: count} (empty means defaults), `profile` {business, audience, tone, language}, which the plugin uses to pick or word its content (with AI connected, the installer may pass rewritten text through the `wbcom_demo_content` filter shape), `people` [user ids], `start_date`, `dry_run`, `step` (a token for start + step).

**seed-demo output:** `created` {kind: [ids]}, `counts`, `next_step` (a token, or null when finished), `notes`.

**seed-demo rules:**
- Each step finishes well inside one request (start + step). The installer loops `next_step`.
- Everything created is recorded by id: an option, a table or a meta marker on custom-table rows, never "by name".
- A second run without removing returns "already seeded". It never duplicates.
- Quiet mode: no real mail and no notifications to real members while seeding.
- It runs the same over WP-CLI, REST, MCP and the installer, through one service in `includes/Demo/` that ships in the release zip (not `bin/`, `tools/` or a dev-only script).

**Installer extras on top** (the installer only adds what crosses plugins):
- the shared cast of people, with avatars and profiles;
- links between plugins (a course's community space, an event's forum topic, a listing owner's job post);
- the site's look (through `reign/update-settings`) and designed pages (through `wbcom-essential/compose-page`);
- the menu, the home page and the "Try the demo" guide;
- a ledger of what it added, so Finish removes the extras and then calls each plugin's `remove-demo`.

## 4. How the code is organised in each plugin

- **One abilities registry file** (for example `includes/Abilities/Registry.php`): one table of rows (name, label, description, route or service, annotations, input and output schema, capability). Annotations are written explicitly, never guessed from the HTTP method. Pro appends rows through one filter.
- **One dispatcher:** abilities run the same REST route (`rest_do_request` as the current user) or the same service the admin screen uses. There is no second copy of the logic.
- **One settings registry** that both the admin screen and get-settings/update-settings read, so a new admin option is automatically reachable by AI.
- **One setup service** that both the wizard and `run-setup` call.
- **One demo service** in `includes/Demo/`, with its content data in `content/demo/*.php` (data, not code) and images in `assets/demo/`. CLI, the admin "Add sample content" button and the abilities all call it.
- **Tests:** a table test that each ability's annotations match its HTTP method, a real HTTP REST and MCP run of each write, and seed then remove returning every count to zero.

## 5. How it feeds the central command

1. **Products screen:** `describe` and `get-setup-state` for every installed plugin. Install and activate come from the installer, licences from the licence SDK.
2. **Set up and manage:** `get-settings`, `update-settings` and `run-setup`, with no forms copied into the installer.
3. **Combinations gallery** (works without AI): each combination is data, made of a name, plugins and example chips. Its "visitors can" line and demo choices come from each plugin's `describe`. The owner picks kinds and counts, the review shows the dry-run results, then the installer builds.
4. **"What are we building?"** (AI connected): the AI reads every `describe`, chooses a mix, then plans the look, pages, settings and `seed-demo` kinds with a profile written for the business. The review shows every dry run, and Build calls the same abilities.
5. **After the build:** the assistant changes anything through the same abilities, previews first, and applies on the admin's click.

## 6. Done means

A plugin is central-command ready when, on a fresh site and on a site upgraded from the previous release:
- `describe`, `get-settings`, `get-setup-state` and `get-demo-state` run over REST and MCP as admin; a subscriber, author or editor without the product capability is refused on every ability, and no member or guest ability is registered;
- `update-settings` with a bad value returns 400, and nothing changes;
- `run-setup` on a fresh site makes `get-setup-state` report complete;
- `seed-demo` gives presentation-ready content with no network access; `remove-demo` returns every count to zero; owner content is untouched;
- debug.log stays empty throughout.
