# Jetonomy - Capabilities

Buyer-level roll-up: what this plugin can actually do, in the words a site owner
would use. The [manifest](audit/manifest.json) lists the parts (87 REST routes /
119 method-endpoints, 302 hooks, 23 tables); this file says what the parts add
up to. Route counts are measured from the live REST index, not from
`register_rest_route()` call sites - one call can register several methods, which
is how the numbers drifted apart in the first place.

Every row is verified against code, with the file that delivers it. Status
values: **YES** shipped and complete, **YES-beta** shipped but young,
**PARTIAL** works with a real caveat stated in the row, **NO** not in the free
plugin (Pro rows live in `../jetonomy-pro/CAPABILITIES.md`).

Verified 2026-12-22 against 2.2.2 (counts from the live REST index and the manifest). When you add or remove a capability, update
this file in the same commit.

## Running a community

| Can it... | Status | Delivered by |
|---|---|---|
| Run a classic threaded forum | YES | `includes/models/class-post.php`, `class-reply.php` |
| Run a Q&A space where answers are voted and one is accepted | YES | `accepted_reply_id` on posts, `includes/models/class-post.php:329` |
| Run an ideas board with a status roadmap | YES | `includes/api/class-posts-controller.php` (idea-status route), roadmap view in `templates/views/` |
| Run a lightweight social feed | YES | `includes/class-feed.php`, `includes/api/class-feed-controller.php` |
| Organise content into categories and sub-communities (spaces) | YES | `includes/models/class-category.php`, `class-space.php` |
| Nest spaces inside spaces | YES | parent handling in `includes/models/class-space.php` |
| Rename the built-in terms (Space, Topic, Reply, Member, Category) to fit the community | YES | Settings > General > Terminology; `jetonomy_label()` + `label_defaults()` in `includes/functions.php`, `jetonomy_label` filter (added 1.9.4) |
| Show a ready-made sample community, and remove it without touching the owner's own posts | YES | Dashboard > Sample content, `wp jetonomy demo-seed` / `demo-cleanup`, `DELETE /admin/demo-data` (409 until `force`); `includes/admin/ajax/class-demo-seeder.php`, `class-demo-content.php` (2.2.2) |
| Identify members by display name, @handle, or both | YES | Settings > General > Member Names; `user_display_name()` in `includes/functions.php` (added 1.9.4) |

## Access, membership and privacy

| Can it... | Status | Delivered by |
|---|---|---|
| Make a space public, private or hidden | YES | `includes/class-visibility.php` |
| Mark a space as mature, so the mobile app hides it until a member opts in | YES | Space settings `mature`; `is_mature` on space and topic objects, `includes/api/class-base-controller.php` (2.2.2) |
| Require approval or an invite to join a space | YES | `includes/models/class-join-request.php`, `class-invite-link.php` |
| Generate and revoke invite links from the front end | YES | `includes/api/class-spaces-controller.php` (invites routes) |
| Remove a space without destroying other members' topics and replies | YES | `DELETE /spaces/{id}` defaults to `mode=transfer`; `includes/models/class-space.php` (`hand_over`, `resolve_successor`) |
| Permanently delete a space and everything in it, as a controlled opt-in | YES | `mode=purge` gated on `allow_space_admin_purge`; `includes/class-space-purge.php` batches it through Action Scheduler |
| Keep a space manageable when its owner deletes their account | YES | `includes/class-privacy.php` transfers to a surviving space admin, or parks it with the site admin |
| Order spaces deliberately within a category | YES | `sort_order` on `POST`/`PATCH /spaces`, drag-reorder in `includes/admin/views/spaces.php` |
| Gate a space behind a membership plan | YES | `includes/adapters/interface-membership-adapter.php` with MemberPress (`class-member-press-adapter.php`) and Paid Memberships Pro (`class-pmpro-adapter.php`) |
| Put paying members on the roster of the spaces their plan grants (so they show in Members and count toward members-only posting) | YES | `includes/class-membership-roster-sync.php` (activation listener + hourly `jetonomy_reconcile_rosters` reconcile); provenance via `jt_space_members.source` so a lapsed plan only removes rows it added (added 1.9.4) |
| Gate on any other membership plugin | PARTIAL | The adapter interface is public and Pro ships more adapters; free ships MemberPress and PMPro only. Anything else needs an adapter. |
| Tell a blocked visitor which plan opens the space | YES | 1.9.0 upgrade-link path, `jetonomy_membership_upgrade_url` |
| Let members delete their own account and data | YES | `DELETE /users/me`, `includes/class-privacy.php` |
| Answer a GDPR export/erase request | YES | `includes/class-privacy.php:16` registers WP core exporters and erasers |

## Moderation and trust

| Can it... | Status | Delivered by |
|---|---|---|
| Give moderators a queue of flagged content | YES | `includes/api/class-moderation-controller.php`, `/community/mod/` |
| Let a space have its own moderators, separate from site admins | YES | `includes/api/class-space-moderation-controller.php`, space roles |
| Stop members publishing under a reserved or impersonating name | YES | `includes/functions.php` (`display_name_choices`, `is_reserved_display_name`), enforced in `PATCH /users/me` |
| Let members choose a public name from their own fields, WordPress-style | YES | `templates/views/edit-profile.php` first/last/nickname plus a "Display name publicly as" select; the app gets the same fields from `GET /users/me` (2.2.2) |
| Rename every member on screen without touching stored data | YES | `jetonomy_user_display_name` filter, honoured by ~39 display surfaces |
| Agree with a partner plugin on what an @handle is | YES | `jetonomy_user_handle` (emit) paired with `jetonomy_resolve_mention_handles` (resolve), both on `user_nicename` |
| Ban or silence a member | YES | `includes/models/class-restriction.php` (ban blocks login, silence blocks posting) |
| Auto-promote members as they participate | YES | Trust levels 0-5, `includes/trust/class-trust-evaluator.php` |
| Catch spam automatically | PARTIAL | Akismet is wired in free; AI-based detection is Pro. |
| Show who changed what | YES | `includes/models/class-activity-log.php`, `class-revision.php` |

## Migrating in

| Can it... | Status | Delivered by |
|---|---|---|
| Import from bbPress | YES | `includes/import/class-bbpress-importer.php` |
| Import from wpForo | YES | `includes/import/class-wpforo-importer.php` |
| Import from Asgaros | YES | `includes/import/class-asgaros-importer.php` |
| Import attachments and hierarchy, not just text | YES | 1.8.0; the importers link media through `includes/models/class-attachment.php` |
| Resume a large import without duplicating | YES | Batched with progress, `includes/import/class-importer.php` |

## Platform and extensibility

| Can it... | Status | Delivered by |
|---|---|---|
| Be driven entirely over REST | YES | 87 routes under `jetonomy/v1`, `includes/api/`. 1.9.4 closed the last two write gaps: tags and space access rules were previously admin-AJAX only |
| Back a mobile app | YES | `includes/api/class-app-config-controller.php`; app sign-in via Application Password, `includes/integrations/class-app-connect.php` |
| Be automated from the terminal | YES | 15 WP-CLI command roots, `includes/cli/` |
| Be extended without forking | YES | 302 hooks (131 actions, 171 filters), see `docs/website/developer-guide/02a-hooks-index.md` |
| Be themed to match the site | YES | `--jt-*` token layer in `assets/css/jetonomy-tokens.css`, adopts the host theme's brand colour |
| Have its templates overridden | YES | `includes/class-template-loader.php`, drop files in `your-theme/jetonomy/` |
| Work right-to-left | YES | Logical CSS properties plus generated `*-rtl.css` |
| Be used through the block editor | YES | 8 blocks, 8 shortcodes |
| Expose itself to AI agents | YES | 19 abilities via the WordPress Abilities API (WP 6.9+), `includes/class-abilities.php` |

## Scale and operations

| Can it... | Status | Delivered by |
|---|---|---|
| Hold a large community without slowing down | YES | 23 purpose-built tables with indexes and denormalised counters, not `wp_posts`; `includes/db/class-schema.php` |
| Paginate large lists cheaply | YES | Offset-based pagination on list endpoints (`after` folds into an OFFSET in `get_pagination()`); space directories page with `LIMIT`/`OFFSET` plus a real `COUNT(*)` since 1.9.4 (`jetonomy_spaces_per_page`) |
| Use Redis or Memcached when present | YES | `includes/class-cache.php` (auto-detects an external object cache) |
| Survive an upgrade without manual DB work | YES | Versioned migrations, `includes/db/class-migrator.php` |
| Be checked before release | YES | `wp jetonomy qa-actions` live checks, 2319 PHPUnit tests (Free and Pro), the CI matrix (lint, PHPStan, WPCS, PHPUnit on PHP 8.1-8.4 x WP 6.7-6.9, Plugin Check, surface smoke) - see README "Quality gates" |

## Not in free

Private messaging, emoji reactions, polls, custom fields, custom badges,
analytics, AI moderation, webhooks, web push, email digest, reply-by-email, SEO
Pro, white label, advanced moderation, anonymous posting, attachment uploads and
site announcements are Jetonomy Pro. See `../jetonomy-pro/CAPABILITIES.md`.

Attachment *display* is free (1.8.0) - a site that drops Pro keeps showing files
already attached; it loses the upload composer, lightbox, PDF viewer and limits.
