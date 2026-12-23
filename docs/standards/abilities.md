# Wbcom Abilities Standard (draft, updated 2026-12-23 against WP 7.2 core)

Goal: every Wbcom product registers what it offers once, on the WordPress core Abilities API. The core AI plugin's chat, MCP clients (MCP Adapter) and REST then use it, and no product builds its own chat, connector or AI screen.
Reference products: Reign, Wbcom Essential and Wbcom Demo Installer. The other Wbcom Collection products follow once the three pass QA.

## Why (tested 2026-12-23 on WP 7.2, AI plugin 1.6.0, MCP Adapter 0.7.4)
- MCP: all 14 Reign/Essential abilities ran from an outside client.
- The AI plugin chat used 0 of them. It admits another plugin's ability only when that ability:
  - is public;
  - has `readonly === true`, `destructive === false` and `open_world === false`;
  - passes a release switch that stays off until WordPress/ai #354 lands.
- No Wbcom repo (24 checked) sets `open_world`.
- The chat's write path (proposal kinds) is `@internal` for now, so writes reach the chat later, not now.

## Rules
1. **Name:** `<product-slug>/<verb>-<noun>`.
   - Core enforces lowercase letters, digits and dashes, with exactly one slash.
   - Verbs: list, get, preview, create, update, apply, insert, build, finish, delete.
   - One category per product: slug = product slug, with a label and description, registered on `wp_abilities_api_categories_init` before any ability.
   - Pro adds to Free's category; it never registers its own.
2. **Exposure (core model, WP 7.2):**
   - Set `meta.public: true`. Core uses it to seed `show_in_rest`; MCP Adapter falls back to it when `mcp.public` is unset; the AI plugin reads it when `ai-workspace.public` is unset. All core abilities use `public: true` and nothing else.
   - Per-channel keys (`show_in_rest`, `mcp.public`, `ai-workspace.public`) only to switch one channel OFF.
   - The product filter (Listora pattern) decides `public`.
   - Site owners can already override any of it with core's `wp_register_ability_args` filter. Document it; don't build a settings screen for it.
3. **Annotations:** set all four explicitly, true to behaviour.
   - Core knows readonly, destructive and idempotent; each defaults to null, meaning "unknown".
   - `open_world` is read by MCP Adapter (`openWorldHint`) and the AI plugin. Core ignores it, but set it anyway.
   - An overwrite with no undo counts as destructive; `destructive: false` means additive only.
   - Anything that calls the network or an LLM counts as open_world.
   - **Never pick annotations to get a nicer HTTP method.**
4. **REST method follows the annotations (core `validate_request_method`):**
   - readonly gives GET;
   - destructive + idempotent gives DELETE;
   - everything else gives POST, including destructive but not idempotent.
   - GET and DELETE take input in the query string as `input[...]`; POST takes `{"input":{...}}` in a JSON body.
   - Every product's developer docs list the method for each ability (Reign c5fae4766 does this).
5. **Schemas:**
   - Input: `type: object`, `additionalProperties: false`, and `default: {}` when every field is optional, so a no-input call works (core get-site-info).
   - Output: a full schema with `required` keys. Core validates output on every run (`validate_output`), so an output that drifts from its schema is an error, not a warning.
   - Enums for fixed choices. No bare `object`. No free HTML unless it goes through the admin field's own sanitiser.
6. **Permission:**
   - A fixed capability goes in `required_capabilities` (core checks it before the callback, as core get-site-info and settings-get do).
   - `permission_callback` is only for checks that depend on the input: row-level checks such as edit_post on the given id (core content-query), and a field's own capability such as `unfiltered_html`.
   - Use the same capability as the matching admin screen. Test that a subscriber is refused.
7. **Let core do what core already does:**
   - Content: register our post types with `show_in_abilities` (7.2) so `core/content-query` lists courses, listings and jobs. Then no `<product>/list-<cpt>` duplicate.
   - Settings: register real options with `register_setting( ..., show_in_abilities )` so `core/settings-get` covers them. Product abilities cover only what core can't: theme mods, custom tables, composite actions.
   - No duplicates of core abilities (site, user, environment info, users and content query, settings-get) or of the AI plugin's (search, read bodies, find admin screens).
8. **One door:** an ability runs the same service as the REST route and the WP-CLI command, either through `rest_do_request` or a shared service class (BuddyNext Registry and WP Sell Services `register_route_ability()` patterns). It never writes models directly beside a REST route that does the same job.
9. **Reads first:** every product ships list/get/preview reads. Those are what reach the AI chat.
10. **Safe writes:**
    - return the old and new values;
    - accept `dry_run`;
    - destructive writes need an explicit `confirm`;
    - consent inputs are never defaulted;
    - batches are all-or-nothing (Reign update-settings);
    - long jobs use start + step abilities, never one blocking call;
    - content writes save a revision first.
11. **Logging and policy use core hooks, never our own layer:**
    - audit logging: `wp_after_execute_ability`;
    - blocking or policy: `wp_ability_permission_result` / `wp_pre_execute_ability`;
    - input normalisation: `wp_ability_normalize_input`.
    - Products add no audit table or permission framework of their own for abilities.
12. **Coverage comes from the product's own registry** (Customizer fields, block catalog, providers, REST routes), never a hand-kept list.
13. **Capability gates are not abilities.** Gate tokens with a no-op execute (MediaVerse, WP Career Board) become capabilities or real actions.
14. **One helper per product** for meta, category and permission, the same shape across products. Reign and Essential each keep one copy, because they install independently.
15. **Tests per product:**
    - MCP from Claude Code;
    - the AI chat with its switch on locally (`wpai_workspace_tool_admission_enabled`);
    - REST with the right method per ability (GET, DELETE or POST);
    - subscriber and bad-input refusals;
    - the dry run leaves the site unchanged;
    - upgrade from the last release with saved data unchanged;
    - live HTTPS with an application password.
    - **every write is run for real (not only as a dry run) over REST and over MCP, never only through WP-CLI or `wp eval`.** WP-CLI loads wp-admin includes that REST and MCP requests do not, so a call to an admin-only function (for example `wp_check_post_lock()`) passes in CLI and fatals for every AI client. Essential 4.8.0 shipped this way on 2026-12-23.
16. **Admin-only functions:** before calling a function from `wp-admin/includes/*`, guard on that exact function and require its file (`if ( ! function_exists( 'wp_check_post_lock' ) ) require_once ABSPATH . 'wp-admin/includes/post.php';`). Never guard on a different function: core moves functions between files (WP 7.2 moved `use_block_editor_for_post_type()` into wp-includes).
18. **Choice fields are checked against their own choices.** A select, radio or page dropdown only accepts a value from its list (a published page or 0 for page pickers; an existing menu for menu locations). One check serves every route to the same setting, so a bulk settings ability can never skip the check a dedicated ability makes.
19. **Coverage follows the admin screen (owner, 2026-12-23):** every option the owner can set in the product's admin is available to AI tools, behind the same capability as that screen (for example `unfiltered_html` for custom JS, `edit_css` for custom CSS).
20. **Admin only (owner, 2026-12-23).** Abilities are the site owner's setup and management surface, used by the admin, the Demo Installer (central command) and the admin's AI assistant. Every ability requires the capability of the plugin's own admin screen (`manage_options` or the product's manage capability, for example `manage_listora_settings`), declared in `required_capabilities`. There are no member, guest or "my-" abilities (my-profile, my-subscriptions, enroll-me, book-appointment...). Member and visitor actions stay on the plugin's REST routes and screens; mobile apps use REST. An admin ability that acts for a member takes an explicit `user_id` (for example the installer seeding as a sample person) and is still admin-only. Reads that return member data are allowed because the caller is an admin, and `public` stays true so the admin's AI and MCP clients can use them; the capability check is what protects them. Tests: a subscriber, an author and an editor without the product capability are all refused on every ability.
17. **No PHP notices on any input.** Test with WP_DEBUG and WP_DEBUG_LOG on, and require an empty debug.log after the test run. Customizer choices can be arrays (image choices), not only strings.
21. **A list or search answers short, with a link to the rest (owner, 2026-12-23).**
    - 10 rows when the caller sends no `per_page`, 100 at most. Fill the default in the shared run step: core does not fill property defaults. Exports keep their own page size.
    - A row holds the key facts only: id, name or title, status, date, its own link where it has a page, and what the list is about (amount and currency for an order). Cut a REST route's row to the output schema once, in the shared registry. First compare each schema with a real row, or the cut removes something needed. A row built by the ability's own callback is short already; leave it, so a filter can still add a field.
    - Long text is cut to about 200 characters. The matching `get-` ability returns all of it; without one the list keeps the full text.
    - `total` and `has_more` say whether there is more. A list with a cursor keeps `next_cursor`.
    - `more_url` is the admin screen with the same list, with the same search and filters where that screen has them. Leave it out when there is no screen. Say in its description that the results can differ a little when the screen lacks a filter.
    - Only the ability's answer changes. The REST routes stay as they are, because the apps and screens use them.
    - Short settings lists without pages (emails, stages, form fields) stay complete.
    - Test one list with more than 10 rows: 10 come back, `total` is right, `has_more` is true, a field outside the schema is gone, and `more_url` opens the screen with the same search.
    - Traps:
      - Compare the top-level fields with the schema too, not only the rows, or the cut drops something like a count per status.
      - A route may send its total only as the `X-WP-Total` header. Read it, or `has_more` is wrongly false.
      - A list ability that is not marked as a list keeps its long answer.
      - Two lists may name their date or link differently; one shared schema then cuts them.
      - A wrong type in an output schema makes the whole ability fail. Run every list with rows in it.
    - Reference: WP Career Board 1.9.0, `core/class-abilities.php`.
22. **No ability deletes a member's account (owner, 2026-12-23).** The site owner does that in the admin screens. Removing a member from a list, suspending or hiding them is not account deletion and stays allowed.
23. **No ability refunds a customer, or records or releases a payout (owner, 2026-12-23).** The site owner does those in the admin screens. Remove an existing one. Reading orders, balances and payout history stays allowed, and so does moving credits, which is not money. Automatic payouts are the same: an ability may read when and how they run, but the settings, import, reset and setup abilities refuse to change it, and the message names the admin screen.
24. **A password that is a setting is a key.** A mailbox or SMTP password, like an API key, is in the settings abilities because the owner types it in the admin screen (rule 19): masked on read, `confirm: true` on change, and its server and user change only together with a new password. A member's login password is never taken or returned.

## How WordPress defines it (reference, WP 7.2 core, MCP Adapter 0.7.4, AI plugin 1.6.0)
- `wp_register_ability( $name, $args )`:
  - required: label, description, category, execute_callback;
  - permission_callback is required unless `required_capabilities` is set;
  - optional: input_schema, output_schema, meta (annotations, public, show_in_rest), ability_class (a custom subclass of WP_Ability).
- Execution order in `WP_Ability::execute()`:
  1. `wp_ability_invoked`;
  2. normalize input (filter);
  3. validate input (filter);
  4. required_capabilities, then permission_callback (filter `wp_ability_permission_result`);
  5. `wp_pre_execute_ability`, which can short-circuit;
  6. `wp_before_execute_ability`;
  7. execute (filter `wp_ability_execute_result`);
  8. validate output (filter);
  9. `wp_after_execute_ability`.
- Core abilities: core/get-site-info and core/settings-get (manage_options), core/get-user-info, core/get-environment-info (view_site_health_checks), core/users-query, core/content-query (row-level checks). All are readonly, all `public: true`.
- MCP Adapter:
  - exposes an ability when `mcp.public` is set, else when `public === true`; a malformed `mcp` value fails closed;
  - `mcp.type` is tool, resource or prompt (default tool);
  - annotations map to readOnlyHint, destructiveHint, idempotentHint and openWorldHint.
- AI plugin chat:
  - admits only abilities that are public, readonly, destructive:false and open_world:false;
  - the release switch is off until WordPress/ai #354;
  - core info and user abilities are never admitted;
  - writes go through proposal kinds, which are @internal for now.

## Audit evidence (2026-12-23)
### Reign 8.2.0 (inc/abilities.php)
- `reign_ability_meta()` (57-68) sets idempotent true always and has no open_world.
- apply-color-scheme clears `site_style_variation` (447-449), so a Site Skin is lost: destructive.
- set-typography, set-site-identity (0 = delete), set-footer-copyright and set-menu-location (menu=0) overwrite with no undo.
- apply-page-layout is a third writer of `reign_wbcom_metabox_data`, beside the metabox save and page-builders.php. It returns a bare boolean, accepts any post type, and skips the BuddyPress directory guard.
- Coverage: `Component::get_fields()` holds the Customizer registry with type sanitisers and a per-field capability (Field.php:132). Exclusions apply:
  - Custom code fields (`unfiltered_html`);
  - login screen and login popup;
  - page mapping;
  - code fields.
### Wbcom Essential 4.8.0 (includes/abilities.php)
- `wbcom_essential_ability_meta()` (46-57) is the same helper, with idempotent = readonly and no open_world.
- update-block should be idempotent:true.
- get-component, get-page-blocks and update-block have bare `object` outputs.
- list-pages and site-counts overlap ai/search-content and ai/get-site-info.
- Block catalog: `includes/ai/component-index.json` (38 blocks, 43 widgets). insert-block reuses the path scheme (913-927), `wbcom_essential_ai_fill_variant`, the post lock and the revision-first save from update-block.
### Wbcom Demo Installer main (eca5a71)
- 0 abilities.
- REST `wbcom-demo/v1` (10 routes, all `manage_options`).
- CLI `wp wbcom-demo`: same static services, called directly.
- One-door gaps: demos, recipes, verify and guide have no REST route; the guide page creation is inline in the CLI (Command.php:693-740); the memory pre-flight is CLI-only.
- Build is start + `step()` with a 2-minute lock. Finish has a preview.
- install calls wbcomdesigns.com, wordpress.org and github.com, so it is open_world. ideas calls an LLM, so it is open_world.
### Collection (Free + Pro)
- BuddyNext: 47 abilities, Registry + REST dispatch. Best shape. No mcp.
- Jetonomy: 38 + 40, literal calls. Writes models directly, so not one door.
- MediaVerse: 17 no-op gate tokens.
- Eventonomy: ~77, route reflection.
- WB Gamification: ~39, rest_do_request, no output schemas.
- Learnomy: 55 + ~46, mixed one-door, Pro has no category.
- MediaShield: ~28, route reflection.
- Listora: ~72 + ~59, route reflection plus an mcp.public filter. Best mcp policy.
- WP Career Board: 12 + 5 gate tokens, no annotations or schemas.
- ConnectPress: ~46, presets, mostly direct calls.
- Kanbanomy: 3 reads, direct calls. Closest to the chat (only open_world missing).
- WP Sell Services: ~92 + 2, `register_route_ability()`. Best Free/Pro reuse.
- WB Ad Manager: 15 + 29, all `manage_options`.
- Product Roadmap and BuddyX Pro: 0.
- Surface not yet covered: about 1,900 REST routes and 100 CLI commands vs about 500 abilities. No product uses `using_abilities()`.
- Clones: ~/work-artifacts/scratch/abilities-audit/.

### Runtime check, 2026-12-23 (WP 7.2, MCP Adapter 0.7.4, AI plugin 1.6.0, isolated Docker sites)
- BuddyNext 1.3.5 + Pro: 77 abilities, 12 categories. 0 public, 0 MCP, 0 AI chat, open_world never set. One door through REST is the reference shape. Card 10632981050.
- Learnomy 2.5.0: 54 Free (8 categories). 0 public, 0 MCP, 0 AI chat. Pro registers only with a licence (routes gate it). Labels for overwrites are wrong. Card 10632981591.
- WPMediaVerse 2.8.1: 17 gate tokens with no input schema; list-media returns `true`. Card 10632982130.
- Common gap across all three: no `meta.public`, so nothing reaches MCP or the AI chat. Reign 8.2.0 and Essential 4.8.0 are the only products that do.
