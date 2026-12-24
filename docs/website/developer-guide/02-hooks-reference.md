# Hooks Reference

> Looking for the COMPLETE list? The generated [Hooks Index](./02a-hooks-index.md) is derived mechanically from the manifest at every release and cannot drift — when this page and the index disagree on a name or argument, the index wins.

Jetonomy is built to be extended cleanly - every hook below is a real, supported extension point. This page is the CURATED reference: it explains what each hook is for and where it fires, and it also documents the Pro extension hooks (marked `jetonomy_pro_*`) that the free plugin's mechanical index does not carry. The complete, count-accurate inventory of hooks the free plugin fires is the generated [Hooks Index](./02a-hooks-index.md). New here? Start with the **[developer cookbook](00-index.md)** for step-by-step recipes (add a profile tab, customise a card, theme with tokens, extend the REST API), and the **[Coming from BuddyPress / BuddyBoss](21-coming-from-buddypress-buddyboss.md)** guide.

`filter` = return a modified value; `action` = run a side effect. Args are listed where documented; the source file always has the full signature. (No hook total is stated here on purpose - a hand-written number drifts; the generated index carries the authoritative count.)

> The 1.8.0 attachment filters (`jetonomy_attachment_card`, `jetonomy_attachments_class`, `jetonomy_rest_attachment_data`) are documented with usage examples on the dedicated **[Attachment Hooks](24-attachment-hooks.md)** page.


## Boot

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_loaded` | action - Fires once per request when Jetonomy has finished booting (plugins_loaded, priority 10). Not fired when Jetonomy is paused on PHP older than 8.1. Since 2.1.0. | `Jetonomy\Jetonomy $jetonomy` (same as `jetonomy()`) | `includes/class-jetonomy.php` |
| `jetonomy_pro_loaded` | action - Fires once per request when Jetonomy Pro has booted and loaded its extensions (plugins_loaded, priority 20). Not fired when Pro does not boot (Jetonomy missing or older than Pro). Since 2.1.0. | `Jetonomy_Pro $jetonomy_pro` (same as `Jetonomy_Pro::instance()`) | `jetonomy-pro/jetonomy-pro.php` |

Use these instead of guessing plugin load order. To check whether Jetonomy is active at all, keep testing `defined( 'JETONOMY_VERSION' )` or `function_exists( 'jetonomy' )`.

```php
add_action( 'jetonomy_loaded', function ( \Jetonomy\Jetonomy $jetonomy ) {
	// Jetonomy's classes, router and settings are ready here.
	add_filter( 'jetonomy_attachments_class', fn( $class ) => $class . ' acme-attachments' );
} );
```

## Posts

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_after_create_post`<br>_action_ | Fires when a post is created (including one held for approval or flagged as spam) and again, with a null request, when a moderator approves a held or spam post that was never live (re-approving a post that was already live does not fire it again). Read the post's status: announce, notify or sync only when it is `publish`. Since 2.0.1 the approval fire is new. | `post_id, space_id, request` | `includes/class-abilities.php` |
| `jetonomy_import_batch_imported`<br>_action_ | Fires once per type after each importer batch with only the topics (`topic`) or replies (`reply`) that batch newly created: `string $source`, `string $type`, `int[] $ids`. Imported history does not fire the create actions (no activity, notifications, webhooks or points), so an integration that must know about it (an external search index, a community card) listens here. A re-run that finds everything already imported fires nothing. `\Jetonomy\Import\Import_Manager::is_running()` is true while a batch runs in the current request only. |
| `jetonomy_after_delete_post`<br>_action_ | Fires after a post is deleted. | - | `includes/api/class-posts-controller.php` |
| `jetonomy_after_post_article`<br>_action_ | Named `_article` (not `_content`) to avoid collision with the existing `jetonomy_after_post_content` FILTER that injects HTML inside the… | `post_id` | `templates/views/single-post.php` |
| `jetonomy_after_post_content`<br>_filter_ | - | `post_id, content` | `templates/views/single-post.php` |
| `jetonomy_draft_saved`<br>_action_ | Fires after a topic is saved as a draft or scheduled (REST create). The request is passed so an extension can persist its own fields (polls, custom fields, attachments) with the draft. Since 2.2.0. | `post_id, space_id, request` | `includes/api/class-posts-controller.php` |
| `jetonomy_after_update_post`<br>_action_ | Fires after a post is updated. | - | `includes/api/class-posts-controller.php` |
| `jetonomy_before_create_post`<br>_filter_ | Filter post data before creation. | `data` | `includes/models/class-post.php` |
| `jetonomy_before_delete_post`<br>_filter_ | Filter whether a post deletion should proceed. | `post_id` | `includes/models/class-post.php` |
| `jetonomy_new_post_fields`<br>_action_ | Fires inside the new-topic form, after the built-in fields. Anonymous Posting's "Post anonymously" checkbox and File Attachments' "Attach files" button render here. | `space` | `templates/partials/compose-fields.php` |
| `jetonomy_new_post_submit_action`<br>_filter_ | - | `url` | `templates/views/new-post.php` |
| `jetonomy_post_actions`<br>_action_ | - | `post_id` | `templates/views/single-post.php` |
| `jetonomy_post_card_after_badges`<br>_action_ | Mirror the listing-card badge hook on the single-post header so Pro markers (notably the site-wide "Announcement" badge) show here too, not… | `$post, $space` | `templates/views/single-post.php` |
| `jetonomy_post_created`<br>_action_ | idea_status, slug, etc.) for the listener to disambiguate by. | - | `includes/models/class-post.php` |
| `jetonomy_post_deleted`<br>_action_ | - | `post_id` | `includes/api/class-posts-controller.php` |
| `jetonomy_post_merged`<br>_action_ | - | `primary_id, secondary_id` | `includes/models/class-post.php` |
| `jetonomy_post_meta_fields`<br>_action_ | Fires after the post body to display custom field values. | `post_id` | `templates/views/single-post.php` |
| `jetonomy_post_publish_transition`<br>_action_ | Fired here for posts created directly as publish; Post::update() fires it for later transitions (pending→publish approval, publish→trash,… | `post_id, delta, created_at` | `includes/models/class-post.php` |
| `jetonomy_prime_topics`<br>_action_ | Fires once before a page of topics is prepared for the API. Load what you add per topic here, in one query. Since 2.2.2. | `object[] $topics` | `includes/api/class-base-controller.php` |
| `jetonomy_post_response`<br>_filter_ | Alias filter matching the Pro custom-fields listener contract - lets extensions append per-post payload (custom field values, etc.) to the… | `response, post` | `includes/api/class-posts-controller.php` |
| `jetonomy_post_updated`<br>_action_ | - | `post_id` | `includes/api/class-posts-controller.php` |
| `jetonomy_posts_query_args`<br>_filter_ | Filter post query parameters before execution. | - | `includes/models/class-post.php` |
| `jetonomy_scheduled_post_published`<br>_action_ | - | `post_id` | `includes/models/class-post.php` |

## Replies

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_after_create_reply`<br>_action_ | Fires when a reply is created (including one held for approval or flagged as spam) and again, with a null request, when a moderator approves a held or spam reply that was never live (re-approving a reply that was already live does not fire it again). Read the reply's status: announce, notify or sync only when it is `publish`. Since 2.0.1 the approval fire is new. | `reply_id, post_id, request` | `includes/class-abilities.php` |
| `jetonomy_after_delete_reply`<br>_action_ | Fires after a reply is deleted. | - | `includes/api/class-replies-controller.php` |
| `jetonomy_after_replies`<br>_action_ | Fires after the replies list renders. | `post_id` | `templates/views/single-post.php` |
| `jetonomy_after_reply_content`<br>_filter_ | Filter appended after a reply's body content. File Attachments renders its attachment card strip here - the reply-side mirror of `jetonomy_after_post_content`. Since 1.7.0. | `content, reply` | `templates/partials/reply-card.php` |
| `jetonomy_after_update_reply`<br>_action_ | Fires after a reply is updated with the full reply object plus context. | - | `includes/api/class-replies-controller.php` |
| `jetonomy_before_create_reply`<br>_filter_ | Filter reply data before creation. | `data` | `includes/models/class-reply.php` |
| `jetonomy_before_delete_reply`<br>_filter_ | Filter whether a reply deletion should proceed. | `reply_id` | `includes/models/class-reply.php` |
| `jetonomy_before_replies`<br>_action_ | Fires before the replies list renders (above both empty state and populated list). | `post_id` | `templates/views/single-post.php` |
| `jetonomy_between_replies`<br>_action_ | Fires after each top-level reply in the replies list. | `post_id, reply` | `templates/views/single-post.php` |
| `jetonomy_replies_query_args`<br>_filter_ | Filter reply query parameters before execution. | - | `includes/models/class-reply.php` |
| `jetonomy_reply_accepted`<br>_action_ | - | `reply_id` | `includes/api/class-replies-controller.php` |
| `jetonomy_reply_actions`<br>_action_ | - | `reply_id` | `templates/partials/reply-card.php` |
| `jetonomy_reply_created`<br>_action_ | content, etc.). | - | `includes/models/class-reply.php` |
| `jetonomy_reply_deleted`<br>_action_ | - | `reply_id` | `includes/api/class-replies-controller.php` |
| `jetonomy_reply_publish_transition`<br>_action_ | Mirrors `jetonomy_post_publish_transition` for the reply path - fired here for replies created directly as publish; Reply::update() fires… | `reply_id, delta, created_at` | `includes/models/class-reply.php` |
| `jetonomy_reply_split`<br>_action_ | - | `new_post_id, reply_ids` | `includes/models/class-reply.php` |
| `jetonomy_reply_unaccepted`<br>_action_ | - | - | `includes/api/class-replies-controller.php` |
| `jetonomy_reply_updated`<br>_action_ | - | `reply_id` | `includes/api/class-replies-controller.php` |

## Voting

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_after_vote`<br>_action_ | - | `user_id, object_type, object_id, vote_value` | `includes/class-abilities.php` |
| `jetonomy_before_vote`<br>_filter_ | Filter whether a vote should proceed. | `user_id, object_type, object_id, vote_value` | `includes/models/class-vote.php` |
| `jetonomy_pro_poll_unvoted`<br>_action_ ·_Pro_ | Fires after a user's votes are removed from a poll. | `$poll_id, $user_id` | `includes/extensions/polls/class-extension.php` |
| `jetonomy_pro_poll_voted`<br>_action_ ·_Pro_ | Fires after a vote is cast or changed on a poll. | `$poll_id, $user_id, $option_ids` | `includes/extensions/polls/class-extension.php` |
| `jetonomy_vote_cast`<br>_action_ | Lets gamification reward the voter directly (the receiver is already covered by reputation). | - | `includes/models/class-vote.php` |
| `jetonomy_vote_retracted`<br>_action_ | Fires after a voter retracts their existing vote. | - | `includes/models/class-vote.php` |

## Spaces & Membership

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_after_create_space`<br>_action_ | Fires after a space is created. | `space_id, request` | `includes/api/class-spaces-controller.php` |
| `jetonomy_after_update_space`<br>_action_ | Fires after a space is updated. | `space, context{space_id,user_id,request}` | `includes/api/class-spaces-controller.php` |
| `jetonomy_before_update_space`<br>_filter_ | Filter whether a space update may be written; return a `WP_Error` to refuse it. Every writer (REST, wp-admin, access rules, WP-CLI, integrations) passes through `Space::update()`, so a plugin that owns a space's visibility, join policy or status can refuse a change from any entry point. | `proceed (true\|WP_Error), space_id, data` | `includes/models/class-space.php` |
| `jetonomy_before_join_space`<br>_filter_ | Filter whether a user should be allowed to join a space. | `user_id, space_id` | `includes/models/class-space-member.php` |
| `jetonomy_import_space_visibility`<br>_filter_ | - | `access, source, forum` | `includes/import/class-asgaros-importer.php` |
| `jetonomy_join_request_approved`<br>_action_ | - | - | `includes/models/class-join-request.php` |
| `jetonomy_space_transferred`<br>_action_ | A space changed hands - owner account deleted, or an explicit delete that chose transfer. | `space_id, from_user_id, to_user_id` | `includes/models/class-space.php` |
| `jetonomy_space_updated`<br>_action_ | A space's visibility, status, join policy or parent really changed (once, whoever wrote it: REST, wp-admin, WP-CLI, integrations). `changes` maps each changed column to `from` and `to`. A same-value save and a title edit fire nothing. A hidden category conceals its spaces with no space write; listen for the category change separately. | `id, changes` | `includes/models/class-space.php` |
| `jetonomy_notification_message`<br>_filter_ | Compose the read-time sentence for a notification type Jetonomy cannot rebuild itself (an add-on type). Return the text in the reader's locale, or null to keep the stored message. | `text, row` | `includes/notifications/class-message-composer.php` |
| `jetonomy_category_updated`<br>_action_ | A category's visibility really changed; a hidden category conceals every space under it though no space row was written. | `id, from, to` | `includes/models/class-category.php` |
| `jetonomy_access_rule_changed`<br>_action_ | An access rule was created, had its grant changed, or was deleted. Rules gate who may enter a space without writing the space row. | `space_id, rule_id, change (created\|updated\|deleted)` | `includes/models/class-access-rule.php` |
| `jetonomy_before_update_post`<br>_filter_ | Refuse a topic edit by returning a `WP_Error` (same shape as `jetonomy_before_update_space`). Runs for every writer; not for counter or timestamp writes, so inspect `$data` and answer `true` for columns you do not care about. REST and wp-admin answer with the error. | `proceed, id, data` | `includes/models/class-post.php` |
| `jetonomy_before_update_reply`<br>_filter_ | Same veto for a reply edit. | `proceed, id, data` | `includes/models/class-reply.php` |
| `jetonomy_post_updated` / `jetonomy_reply_updated`<br>_action_ | Fired once by `Post::update()` / `Reply::update()` after an edit, for every writer (2.2.0; before, only the REST and wp-admin edit routes fired it). Not fired for counter or timestamp writes. | `id, space_id, user_id` | `includes/models/class-post.php`, `class-reply.php` |
| `jetonomy_host_owns`<br>_filter_ | A host plugin (BuddyNext) answers `true` for a surface it owns and Jetonomy yields: `auth` (the `/auth/*` account routes are not registered, the login block links to `wp_login_url()`), `notification_prefs` (Web and Email matrix replaced by one link), `digest_prefs` (digest row hidden), `setup` (no activation redirect). | `owns, surface` | `includes/functions.php` |
| `jetonomy_setup_steps`<br>_filter_ | Which setup wizard steps show: `basics`, `space`. Done is always last. | `steps` | `includes/admin/views/setup-wizard.php` |
| `jetonomy_erase_user_pass`<br>_filter_ | Account delete runs as a cursor job (`jetonomy_erase_user`: user id, blog id, page). An extension erases one bounded slice of its own rows and returns `work` plus the rows it touched; the job repeats until a slice touches nothing. | `work, uid, batch, page` | `includes/class-privacy.php` |
| `jetonomy_user_erased`<br>_action_ | A departing member's community data was erased on this site (once). | `uid` | `includes/class-privacy.php` |
| `jetonomy_space_purged`<br>_action_ | A space and everything it owned was permanently removed. `removed` maps `table.column:ref` to rows deleted. | `space_id, removed` | `includes/class-space-purge.php` |
| `jetonomy_space_members_purged`<br>_action_ | The members of a space that is being deleted, announced just BEFORE their rows are removed (they go in bulk, so `jetonomy_user_left_space` never fires per member). One call per chunk of up to 500 ids, ascending; it can repeat if an interrupted purge resumes, so a listener must be idempotent. Use it to take back points or badges given for joining. | `space_id, user_ids` | `includes/class-space-purge.php` |
| `jetonomy_space_purge_batch`<br>_action_ | Action Scheduler continuation for a batched purge; re-enqueued until the space drains. Not intended as an extension point. | `args{space_id}` | `includes/class-space-purge.php` |
| `jetonomy_join_request_created`<br>_action_ | - | `request_id` | `includes/cli/journeys/class-member-journey.php` |
| `jetonomy_join_request_denied`<br>_action_ | - | - | `includes/models/class-join-request.php` |
| `jetonomy_max_space_pins`<br>_filter_ | - | - | `includes/api/class-posts-controller.php` |
| `jetonomy_membership_activated`<br>_action_ | A membership adapter granted the member a level: a plan, a subscription, a group or a course enrolment, free or paid. It means access, not payment; to act only on bought levels, check `\Jetonomy\Adapters\Adapter_Registry::membership_level_is_purchase( $level_id )`. | `user_id, level_id, adapter` | `includes/adapters/class-member-press-adapter.php` |
| `jetonomy_membership_deactivated`<br>_action_ | The member lost a level an adapter had granted (lapsed, cancelled, unenrolled). The counterpart of `jetonomy_membership_activated`. | `user_id, level_id, adapter` | `includes/adapters/class-member-press-adapter.php` |
| `jetonomy_new_space_fields`<br>_action_ | Fires inside the create-space form, after the built-in fields. | - | `templates/views/new-space.php` |
| `jetonomy_post_list_results_for_space`<br>_filter_ | Lets Pro extensions (site-announcements / super-sticky) inject cross-space pinned posts at the top of every space's view without each space… | `$results, $space_id, $user_id, $is_privileged, $sort, $offset` | `includes/models/class-post.php` |
| `jetonomy_pro_ai_member_hourly_limit`<br>_filter_ ·_Pro_ | Filter the per-user hourly AI request limit. | - | `includes/extensions/ai/class-extension.php` |
| `jetonomy_pro_ai_member_min_trust`<br>_filter_ ·_Pro_ | Filter the minimum trust level for member-facing AI. | - | `includes/extensions/ai/class-extension.php` |
| `jetonomy_pro_ai_suggestion_space_types`<br>_filter_ ·_Pro_ | - | - | `includes/extensions/ai/class-suggester.php` |
| `jetonomy_show_sidebar_top_members`<br>_filter_ | Hide the Top Members widget. Called only when the owner has it switched on (since 2.1.0). | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_after_top_members`<br>_action_ | Insert a custom widget or ad after the Top Members section. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_before_top_members`<br>_action_ | Insert a custom widget or ad before the Top Members section. | - | `templates/partials/sidebar.php` |
| `jetonomy_space_display_fields`<br>_action_ | Fires in the space header to display custom field values (context = space). | `space` | `templates/views/space.php` |
| `jetonomy_space_edit_fields`<br>_action_ | Fires inside the edit-space form, after the built-in fields. | `space` | `templates/views/space-edit.php` |
| `jetonomy_space_feed_posts`<br>_filter_ | Filters the posts included in a space RSS feed. | `posts, space` | `includes/class-feed.php` |
| `jetonomy_space_listing_visibility_sql`<br>_filter_ | Filter the space-listing visibility SQL predicate. | `result, user_id, alias` | `includes/models/class-space.php` |
| `jetonomy_space_member_joined`<br>_action_ | Alias of `jetonomy_user_joined_space` without the role arg - matches the Pro webhooks listener contract. | - | `includes/models/class-space-member.php` |
| `jetonomy_space_member_left`<br>_action_ | Alias matching the Pro webhooks listener contract. | - | `includes/models/class-space-member.php` |
| `jetonomy_space_members_per_page`<br>_filter_ | - | - | `templates/views/space-members.php` |
| `jetonomy_space_pending_requests_shown`<br>_filter_ | - | - | `templates/views/space-members.php` |
| `jetonomy_space_role_permissions`<br>_filter_ | Filter the permissions granted to a space role. | `permissions, role` | `includes/permissions/class-permission-engine.php` |
| `jetonomy_space_tabs`<br>_filter_ | Add, remove, reorder, or relabel the tabs on a space page. | `$tabs, $space, $show_members` | `templates/views/space.php` |
| `jetonomy_spaces_per_page`<br>_filter_ | How many spaces a directory page renders before Load More. Default 24. Applies to the community home's uncategorized grid and to category pages, both of which rendered every space with no limit before 1.9.4. | `24` | `templates/views/home.php`, `templates/views/category.php` |
| `jetonomy_home_member_hint`<br>_filter_ | The one-line "where posting happens" hint shown to logged-in members on the community home so the root is not a dead end. Return an empty string to hide it, or reword it. Uses the configured space/topic/member labels by default. Added 1.9.4. | `string $hint` | `templates/views/home.php` |
| `jetonomy_spaces_query_args`<br>_filter_ | Filter space query parameters before execution. | - | `includes/models/class-space.php` |
| `jetonomy_use_frontend_space_edit`<br>_filter_ | Default true since G5 shipped in 1.4.0. | `use_frontend` | `includes/functions.php` |
| `jetonomy_user_joined_space`<br>_action_ | - | `user_id, space_id` | `includes/models/class-space-member.php` |
| `jetonomy_user_left_space`<br>_action_ | Fires when a user is removed from a space. | - | `includes/models/class-space-member.php` |
| `jetonomy_display_timezone`<br>_filter_ | The one timezone every stored UTC time is shown in; return another `DateTimeZone` to show a member their own. Used by `display_timezone()`, `date_label()`, `datetime_local_input()` and the schedule and invite-expiry save parsers. | `timezone (DateTimeZone), user_id` | `includes/functions.php` |

## Profiles

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_profile_notification_types`<br>_filter_ | Notification types a member can switch on or off on **Edit Profile** (type slug to label). Jetonomy Pro adds `announcement` while Site announcements is on. Since 2.1.0. | `array $notif_types` | `templates/views/edit-profile.php` |
| `jetonomy_profile_after_stats`<br>_action_ | Fires after the user stats bar on the profile page. | `user_id` | `templates/views/user-profile.php` |
| `jetonomy_profile_display_fields`<br>_action_ | Fires after the stats bar to display custom profile field values. | `user_id` | `templates/views/user-profile.php` |
| `jetonomy_profile_edit_fields`<br>_action_ | Fires after the standard profile edit fields, before submit. | `user_id` | `templates/views/edit-profile.php` |
| `jetonomy_profile_response`<br>_filter_ | Filter the user profile REST response. | `response, user` | `includes/api/class-users-controller.php` |
| `jetonomy_profile_tabs`<br>_filter_ | Add, remove, reorder, or relabel the tabs shown under a member's profile header. | `$tabs, $user, $is_own` | `templates/views/user-profile.php` |
| `jetonomy_profile_url`<br>_filter_ | Allows third-party plugins (BuddyPress, BuddyBoss, Ultimate Member) to override where a "view this member" link points to. | `url, user_id` | `includes/functions.php` |
| `jetonomy_profile_action_url`<br>_filter_ | Override where Jetonomy's OWN profile deep-links point (edit profile, notification settings, badges, digest preferences). Separate from `jetonomy_profile_url` so these stay on the community profile even when member profiles are routed off-site to another plugin. Added 1.9.4. | `url, action, user_id` | `includes/functions.php` |
| `jetonomy_display_name_choices`<br>_filter_ | The names a member may publish as. **Security boundary** - `PATCH /users/me` rejects anything not in this list, so never add unvalidated input. | `choices, user` | `includes/functions.php` |
| `jetonomy_reserved_display_names`<br>_filter_ | Names nobody may publish as (admin, support, moderator, the site title...). Compared lowercased and whitespace-collapsed, exact match only. | `reserved, normalized` | `includes/functions.php` |
| `jetonomy_user_display_name`<br>_filter_ | The name shown for a member on every display surface - bylines, member lists, the name beside an avatar. Return `user_nicename` to show handles instead of real names. Does **not** affect REST/CLI payloads. | `name, user` | `includes/functions.php` |
| `jetonomy_restriction_issued`<br>_action_ | A ban, silence or IP ban row was stored. Never fires for a refused or duplicate request. | `id, user_id, type, space_id, issued_by, expires_at` | `includes/models/class-restriction.php` |
| `jetonomy_restriction_lifted`<br>_action_ | A restriction row was removed, by a moderator (`actor` is their ID) or by its expiry passing (`actor` is 0). A second lift of the same row does not fire. | `id, user_id, type, space_id, actor` | `includes/models/class-restriction.php` |
| `jetonomy_default_handle`<br>_filter_ | The non-email handle given to a new member whose WordPress nicename would be their email login (also used by `wp jetonomy repair-handles`). Return `''` to keep WordPress's own nicename; a host that owns handles returns its own, which must be unique. | `handle, display_name, exclude_id` | `includes/class-handles.php` |
| `jetonomy_user_handle`<br>_filter_ | The `@handle` shown for a member - typeahead, profile title, schema. **Must be paired with `jetonomy_resolve_mention_handles`**, or the composer offers a mention the parser cannot resolve. | `handle, user` | `includes/functions.php` |
| `jetonomy_resolve_mention_handles`<br>_filter_ | Claim a typed `@handle` for a user before core fields are tried. This is how a partner plugin resolves its own custom profile slug. | `map, handles` | `includes/class-mentions.php` |

## Terminology

Owners rename the built-in nouns under Settings > General > Terminology (Space, Topic, Reply, Member, Category). These filters let a plugin override any label programmatically - e.g. to source the Member label from a BuddyPress/BuddyBoss profile component.

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_label`<br>_filter_ | The resolved label for any product noun (`space`, `topic`, `reply`, `member`, `category`), after the owner's custom label and defaults are applied. The single seam every display surface routes through. Added 1.9.4. | `string $label, string $noun, bool $plural, bool $lower` | `includes/functions.php` |
| `jetonomy_space_label`<br>_filter_ | Back-compat filter for the Space label only (predates `jetonomy_label`). Still fires for `space`, so existing consumers keep working. | `string $label, bool $plural, bool $lower` | `includes/functions.php` |

## Roadmap

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_idea_status_changed`<br>_action_ | Re-fires from the REST controller are tolerated: the controller snapshots `$previous_status` before this call, so a duplicate fire would… | - | `includes/models/class-post.php` |

## Moderation

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_after_create_flag`<br>_action_ | - | - | `includes/api/class-moderation-controller.php` |
| `jetonomy_after_resolve_flag`<br>_action_ | - | - | `includes/moderation/class-moderation-service.php` |
| `jetonomy_content_moderated`<br>_action_ | - | `action, type, id, moderator_id` | `includes/moderation/class-moderation-service.php` |
| `jetonomy_held_item_notes`<br>_filter_ | Why items were held or marked as spam, one call per page of items. Return `item_id => sentence`. With `$audience` `'moderator'` the sentence shows under the item in every queue (front end, space, wp-admin) and as `held_note` in `GET /moderation/queue`; with `'author'` (since 2.2.2) it is the plain reason told to the member who wrote it, on their held topic and in the notification of an automatic hold. Jetonomy Pro's AI review answers it; return the array you were given when you have nothing to add. | `$notes (array<int,string>), $kind ('post' or 'reply'), $ids (int[]), $audience ('moderator' or 'author')` | `includes/moderation/class-moderation-service.php` |
| `jetonomy_flag_created`<br>_action_ | - | `flag_id` | `includes/api/class-posts-controller.php` |
| `jetonomy_flag_resolved`<br>_action_ | - | `flag_id, action` | `includes/moderation/class-moderation-service.php` |
| `jetonomy_moderation_flag_resolution`<br>_filter_ | Filter the status applied to an object's pending flags when it is moderated directly (outside the flag-resolution flow). | `flag_status, action, type, id, user_id` | `includes/moderation/class-moderation-service.php` |
| `jetonomy_moderation_per_page`<br>_filter_ | - | - | `templates/views/moderation.php` |

## Trust & Reputation

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_pro_ai_review_exempt_trust_level`<br>_filter_ ·_Pro_ | Filter the trust level at which members skip AI review. | - | `includes/extensions/ai/class-batch-reviewer.php` |
| `jetonomy_pro_badge_earned`<br>_action_ ·_Pro_ | Fires when a user earns a badge. | `$user_id, $badge_id, $badge` | `includes/extensions/custom-badges/class-extension.php` |
| `jetonomy_pro_badge_revoked`<br>_action_ ·_Pro_ | Fires when a badge is revoked from a user (`$removed` is the removed row). | `$user_id, $badge_id, $removed` | `includes/extensions/custom-badges/class-extension.php` |
| `jetonomy_reputation_changed`<br>_action_ | Fires after a user's reputation has been adjusted. `$action` is `<original_action>_revoked` for a revocation. `$context` carries `object_type` and `object_id`, plus `voter_id` for a vote and `reporter_id` for a report. | `$user_id, $action, $delta, $context` | `includes/trust/class-reputation.php` |
| `jetonomy_reputation_points_for`<br>_filter_ | Runs after the admin override + hardcoded fallback resolve, so filter listeners see the final number that would apply. | `$points, $action` | `includes/trust/class-reputation.php` |
| `jetonomy_reputation_points_map`<br>_filter_ | Use this to add new action keys or wholesale-replace the scoring table (e.g. | - | `includes/trust/class-reputation.php` |
| `jetonomy_reputation_pre_change`<br>_filter_ | Use this to scale deltas during campaigns ("double points weekend"), veto for sandboxed users (return 0), or redirect rep to an external… | - | `includes/trust/class-reputation.php` |
| `jetonomy_trust_level_changed`<br>_action_ | - | `user_id, old_level, new_level` | `includes/class-cli.php` |
| `jetonomy_trust_level_pre_change`<br>_filter_ | - | - | `includes/class-cli.php` |
| `jetonomy_trusted_proxies`<br>_filter_ | Trusted reverse-proxy / CDN addresses (exact REMOTE_ADDR match). | `proxies` | `includes/functions.php` |

## Notifications

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_notification_created`<br>_action_ | Fires after a web notification row is created. Since 2.0.1 an 8th argument carries the community notification contract payload (see below) — existing listeners with fewer `accepted_args` (e.g. Pro's web-push, 7) never receive it. For `reply_to_post` the payload is about the topic (`object_type` `post`, its link, `group_key` `reply_to_post_{topic id}`) and carries `message_grouped`, `message_single` (the one-person sentence, `{actor}` token) and `item_type` `reply` / `item_id` (the reply this event came from), so a host shows several replies as one row and keeps who did what; `reply_to_reply` stays per reply. Content posted anonymously is never attributed: the payload's `actor_id` is `0` and its `reply_to_post` stays per reply (never grouped), so a host cannot name the member. | `notification_id, user_id, type, object_type, object_id, message, link, payload` | `includes/notifications/class-notifier.php`, `includes/class-mentions.php` |
| `jetonomy_community_notification_types`<br>_filter_ | Declares Jetonomy's notification types (`slug => label, description, default_on`) so a host plugin (BuddyNext) can list one settings switch per type. Declaring stands down the host's older undifferentiated mirror of every Jetonomy notification. | `types` | `includes/notifications/class-community-notification-contract.php` |
| `jetonomy_community_notification_visible`<br>_filter_ | Answers, per bell page, which rows the viewer may still see, by the same rule as Jetonomy's own notifications list (`Notification::targets_visible()`): hides a globally banned or blocked actor and a post/reply that is not published, except `moderation` and `flag_resolved`, which stay. A target with `item` = true is one event inside a grouped host row: a reply that no longer exists is answered false for it (a whole notification about a missing target stays visible, the removal signal deletes its row). Batched — at most one query per table regardless of page size. | `visible, viewer_id, targets` | `includes/notifications/class-community-notification-contract.php` |
| `jetonomy_community_notification_removed`<br>_action_ | Fires on a PERMANENT delete only so a host removes every bell row about the object. `object_type` is `post` or `reply` (from `Post::delete()` / `Reply::delete()`, and for every topic and reply a space purge removes) or `space` (once, when a space is purged, for space-level rows such as join requests). Trash is visibility, not removal. | `object_type, object_id` | `includes/notifications/class-community-notification-contract.php`, `includes/class-space-purge.php` |
| `jetonomy_community_notification_read`<br>_action_ | Fires when one member has read everything about an object, so a host marks THAT member's bell rows for it read and leaves every other recipient's alone (unlike `_removed`, which deletes all of them). Fired by `Notification::mark_read_for_object()`, which also marks Jetonomy's own rows; Jetonomy Pro calls it when a member opens a private conversation or replies in it (`object_type` `message`, `object_id` the conversation id). Fires even when Jetonomy had no unread row, because the host's may still be unread. Since 2.0.1. | `object_type, object_id, user_id` | `includes/models/class-notification.php` |
| `jetonomy_notifications_prompt`<br>_action_ | Prints an opt-in prompt inside the notifications UI. `context` is `panel` (the bell dropdown in the community header) or `page` (top of the Notifications page). Jetonomy Pro's Web Push renders its push opt-in here. Since 2.0.7. | `context` | `templates/partials/header.php`, `templates/views/notifications.php` |
| `jetonomy_deliver_notification`<br>_action_ | Internal to Jetonomy Pro, not a general extension point: Pro private messages use it (type `message`) and its arguments may change with Pro. Free's Notifier listens and applies per-type member preferences, the block gate, `jetonomy_notification_created` (push + host contract) and email. Pro fires it once per unread conversation, until the recipient reads it. Since 2.0.1. | `user_id, actor_id, type, object_type, object_id, message` | `includes/notifications/class-notifier.php` |
| `jetonomy_pro_message_notified`<br>_action_ ·_Pro_ | Fires after message notifications are dispatched. | `$conversation_id, $sender_id, $preview` | `includes/extensions/private-messaging/class-extension.php` |

## Email

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_create_reply_from_email`<br>_action_ ·_Pro_ | Fire action for core Jetonomy to create the reply. | `$post_id, $user_id, $content, 'reply_by_email'` | `includes/extensions/reply-by-email/class-extension.php` |
| `jetonomy_disposable_email_domains`<br>_filter_ | Filter the list of disposable email domains rejected on register. | `domains` | `includes/api/class-auth-controller.php` |
| `jetonomy_email_accent_color`<br>_filter_ | Filter the accent color used in the email header accent-bar and CTA. | `color` | `includes/notifications/class-notifier.php` |
| `jetonomy_email_body`<br>_filter_ | Filter the email body/intro text. | `body, template` | `includes/notifications/class-notifier.php` |
| `jetonomy_email_headers`<br>_filter_ | Filter the headers before sending. | `headers` | `includes/notifications/class-notifier.php` |
| `jetonomy_email_html`<br>_filter_ | Final filter on the rendered HTML. | `html, template` | `includes/notifications/class-notifier.php` |
| `jetonomy_email_logo_url`<br>_filter_ | Filter the logo URL shown in the email header. | `url` | `includes/notifications/class-notifier.php` |
| `jetonomy_email_subject`<br>_filter_ | Filter the email subject before sending. | `subject, template` | `includes/notifications/class-notifier.php` |
| `jetonomy_email_template_context`<br>_filter_ | Filter the full context passed into email templates. | `context, template` | `includes/notifications/class-notifier.php` |
| `jetonomy_email_template_path`<br>_filter_ | Filter the resolved email template path. | `path, template` | `includes/notifications/class-notifier.php` |
| `jetonomy_email_verified`<br>_action_ | - | `user_id` | `includes/api/class-auth-controller.php` |
| `jetonomy_notification_email_headers`<br>_filter_ | - | `headers` | `includes/adapters/class-wp-mail-adapter.php` |

## Templates & Layout

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_mobile_tabs`<br>_filter_ | The tabs of the phone bottom bar, in order. Each tab is `key`, `label`, `url`, `icon` and optional `active`, `badge`, `host`, `primary`, `menu`, `sheet`, `direct`, `login`. Reorder, add or remove tabs. The bar is not shown when BuddyNext is active. Since 2.1.0. | `array $tabs`, `bool $logged_in` | `templates/partials/header.php` |
| `jetonomy_after_content`<br>_action_ | Fires after the main content container closes, before the app wrapper closes. | `type, object_id` | `includes/class-template-loader.php` |
| `jetonomy_before_content`<br>_action_ | Fires inside the Jetonomy app wrapper, before the header partial and content container. | `type, object_id` | `includes/class-template-loader.php` |
| `jetonomy_check_content`<br>_filter_ | Check content against moderation rules before it is stored or published. Return `null`, `'flag'`, `'hold'`, `'block'` or `'spam'`. Runs on every create and publish path (REST, draft publish and scheduled publish, abilities, reply by email) and on edits. | `action, data, space_id, author_id` | `includes/moderation/class-moderation-service.php` |
| `jetonomy_header_logo`<br>_filter_ | Filter the header logo URL used by Jetonomy-rendered surfaces. | `url` | `includes/functions.php` |
| `jetonomy_header_nav_items`<br>_action_ | - | `user_id` | `templates/partials/header.php` |
| `jetonomy_member_card_after`<br>_action_ | Append a per-member badge, link, or action here. | `$member, $space` | `templates/views/space-members.php` |
| `jetonomy_show_sidebar`<br>_filter_ | Allow bridge plugins to suppress Jetonomy's sidebar (e.g. | `show` | `templates/partials/sidebar.php` |
| `jetonomy_show_sidebar_about`<br>_filter_ | - | - | `templates/partials/sidebar.php` |
| `jetonomy_show_sidebar_managed_by`<br>_filter_ | - | - | `templates/partials/sidebar.php` |
| `jetonomy_show_sidebar_popular_tags`<br>_filter_ | Hide the Popular Tags widget. Called only when the owner has it switched on (since 2.1.0). | - | `templates/partials/sidebar.php` |
| `jetonomy_show_sidebar_trending`<br>_filter_ | Hide the Trending widget. Called only when the owner has it switched on (since 2.1.0). | - | `templates/partials/sidebar.php` |
| `jetonomy_ability_create_refusal`<br>_filter_ | Return a WP_Error to stop the create-space or create-post ability. Pro answers it with any Required custom field, since an ability cannot fill one (since 2.2.2). | `refusal, kind, space_id, input` | `includes/class-abilities.php` |
| `jetonomy_search_extra_post_ids`<br>_filter_ | Add topic ids that match a search through text Jetonomy does not index, such as Pro's searchable custom fields. Capped at 200; every other search guard still applies (since 2.2.2). | `ids, q` | `includes/search/class-fulltext-search.php` |
| `jetonomy_post_card_time`<br>_filter_ | The time a topic card shows, as a UTC MySQL datetime. Default is when the topic was created; return `$post->last_reply_at` to show the latest activity, which the Latest sort follows (since 2.2.2). | `time, post, context` | `includes/functions.php` |
| `jetonomy_show_topic_views_in_lists`<br>_filter_ | Return false to hide the view count on topic rows and feed cards. The topic page keeps it (since 2.2.2). | `show, post` | `includes/functions.php` |
| `jetonomy_sidebar_about_after_meta`<br>_action_ | Fires inside the sidebar About card, after the meta tags. | `space_id` | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_after`<br>_action_ | Fires at the bottom of the Jetonomy sidebar, after all widgets render. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_after_about`<br>_action_ | Fires in the sidebar immediately after the "About" space card closes. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_after_managed_by`<br>_action_ | Insert a custom widget or ad after the Managed-by card. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_after_popular_tags`<br>_action_ | Insert a custom widget or ad after the Popular Tags section. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_after_trending`<br>_action_ | Insert a custom widget or ad after the Trending section. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_auth_card`<br>_filter_ | Allow integrations to suppress the auto-rendered auth card. | `html` | `includes/class-blocks.php` |
| `jetonomy_sidebar_before`<br>_action_ | Fires at the top of the Jetonomy sidebar, before any widgets render. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_before_about`<br>_action_ | Insert a custom widget or ad before the About card. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_before_managed_by`<br>_action_ | Insert a custom widget or ad before the Managed-by card. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_before_popular_tags`<br>_action_ | Insert a custom widget or ad before the Popular Tags section. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_before_trending`<br>_action_ | Insert a custom widget or ad before the Trending section. | - | `templates/partials/sidebar.php` |
| `jetonomy_sidebar_widgets`<br>_filter_ | The sidebar widget list (`id`, `enabled`) in display order, after the owner's Appearance setting. The only way to switch on a widget the owner turned off, or to reorder. Since 2.1.0. | `widgets` | `includes/helpers.php` |
| `jetonomy_space_card_after`<br>_action_ | Fires at the end of each space card (home, category and search grids), inside the card and outside its title link since 2.1.0. Append a per-space badge, link, or action here. | `$space` | `includes/helpers.php` |
| `jetonomy_template_map`<br>_filter_ | Values may be relative (resolved against plugin_dir/theme_dir) or absolute paths (starting with /). | `map` | `includes/class-template-loader.php` |

## Theme & CSS

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_dynamic_css`<br>_filter_ | The string already contains the container width, palette tokens, font-inherit rules, the host-theme colour-adoption chain, density rules… | `$css, $settings` | `includes/class-template-loader.php` |

## SEO

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_seo_meta`<br>_filter_ | @type string $title         OG/Twitter title. | - | `includes/class-template-loader.php` |
| `jetonomy_schema`<br>_filter_ | The primary schema.org entity for a route. A page gets ONE primary entity - adjust it here rather than emitting a competing one. Return `null` to suppress. | `schema, route` | `includes/seo/class-schema-markup.php` |

## Media & Uploads

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_upload_allowed_types`<br>_filter_ | The extension-to-MIME allow-list checked before `POST /media` accepts a file (extension AND sniffed MIME must both resolve to an allowed type; SVG is always excluded). Free defaults to images only. File Attachments widens this to add PDF and Office types. | `types` | `includes/api/class-media-controller.php` |
| `jetonomy_upload_max_size`<br>_filter_ | The maximum accepted upload size in bytes, checked before `POST /media` accepts a file. Defaults to the smaller of the server's max upload size and 10 MB. | `max_bytes` | `includes/api/class-media-controller.php` |

## Query filters

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_search_query_args`<br>_filter_ | Filters the search query args before the query is built. | `args` | `includes/api/class-search-controller.php` |
| `jetonomy_users_query_args`<br>_filter_ | Filter user/leaderboard query parameters before execution. | - | `includes/api/class-leaderboards-controller.php` |

## Admin

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_settings_schema`<br>_filter_ | The settings a REST or CLI write may set (key to JSON schema plus `section`). Add a key only together with the sanitizer branch that cleans it, or it is accepted and not saved. Since 2.1.0. | `array $schema` | `includes/class-settings.php` |
| `jetonomy_settings_updated`<br>_action_ | Fires after the Jetonomy settings option changed, from the settings form, REST, WP-CLI or a direct write. Since 2.1.0. | `string[] $changed` (keys whose value changed), `string $source` (`form`, `rest` or `cli`) | `includes/class-settings.php` |
| `jetonomy_admin_dashboard_after_stats`<br>_action_ | Fires after the dashboard stat cards. | - | `includes/admin/views/dashboard.php` |
| `jetonomy_admin_dashboard_widgets`<br>_action_ | Fires to render additional dashboard widgets. | - | `includes/admin/views/dashboard.php` |
| `jetonomy_admin_footer_text`<br>_filter_ | Filter the admin footer text shown on Jetonomy admin pages. | `text` | `includes/admin/class-admin.php` |
| `jetonomy_admin_license_tab_content`<br>_action_ | - | - | `includes/admin/views/settings.php` |
| `jetonomy_admin_menu_icon`<br>_filter_ | - | `icon` | `includes/admin/class-admin.php` |
| `jetonomy_admin_menu_label`<br>_filter_ | - | `label` | `includes/admin/class-admin.php` |
| `jetonomy_admin_moderation_tab_content`<br>_action_ | Fires to render additional moderation tab content. | `active_tab` | `includes/admin/views/moderation.php` |
| `jetonomy_admin_moderation_tabs`<br>_action_ | Fires to render additional moderation tabs. | - | `includes/admin/views/moderation.php` |
| `jetonomy_admin_render_extensions`<br>_action_ | Fires to render the Extensions page content. | - | `includes/admin/class-admin.php` |
| `jetonomy_admin_settings_tab_content`<br>_action_ | - | `tab, group` | `includes/admin/views/settings.php` |
| `jetonomy_admin_settings_tabs`<br>_action_ | - | - | `includes/admin/views/settings.php` |
| `jetonomy_admin_space_edit_tab_content`<br>_action_ | Fires to render additional space edit tab content. | `space_id, tab` | `includes/admin/views/space-edit.php` |
| `jetonomy_admin_space_edit_tabs`<br>_action_ | Fires to render additional space edit tabs. | `space_id` | `includes/admin/views/space-edit.php` |

## REST

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_app_config`<br>_filter_ | Filter the mobile app config payload (branding + feature flags) served by `GET /app/config`. Pro consumes it to set `app_enabled` and inject white-label branding. Since 1.6.0. | `data, request` | `includes/api/class-app-config-controller.php` |
| `jetonomy_app_enabled`<br>_filter_ | Whether the mobile app may sign in to this site. Off by default; Jetonomy Pro turns it on. `GET /app/config` reports it as `app_enabled`, and while it is false app sign-in, the app-connect exchange and WordPress's authorize screen for the app refuse with `403 jetonomy_app_disabled`. Since 2.2.2. | `enabled` | `includes/functions.php` |
| `jetonomy_min_app_version`<br>_filter_ | Lowest app version the site supports, sent as `min_app_version` in `GET /app/config`. An older app build asks the member to update. Default `''` (no floor). Since 2.2.2. | `version` | `includes/api/class-app-config-controller.php` |
| `jetonomy_app_counts`<br>_filter_ | Filter the app's badge counts served by `GET /app/counts`: `notifications` (unread notifications) and `messages` (unread conversations, `null` when the site has no private messaging). Pro fills `messages`. Since 2.2.2. | `counts, user_id` | `includes/api/class-app-config-controller.php` |
| `jetonomy_pro_expected_app`<br>_filter_ ·_Pro_ | Which app this site expects, sent as `expected_app` in `GET /app/config`. Default `'jetonomy'` (the standalone Jetonomy app); a white-label build returns its own id, and an app with a different id tells the member it is the wrong app. A Free-only site never sends the key. Since 2.2.2. | `app` | `jetonomy-pro/includes/class-jetonomy-pro.php` |
| `jetonomy_pro_app_push_data`<br>_filter_ ·_Pro_ | Filter the data a native app push carries (`type`, `id`, `object_type`, `object_id`, `notification_type`, `notification_id`, `url`, `site`), which the app uses to open the right screen on tap. Since 2.2.2. | `data, row` | `jetonomy-pro/includes/extensions/web-push/class-extension.php` |
| `jetonomy_rest_prepare_notification`<br>_filter_ | Filter the REST response data for a single notification. | `response, notification` | `includes/api/class-notifications-controller.php` |
| `jetonomy_rest_prepare_post`<br>_filter_ | Filter the REST response data for a single post. | `response, post` | `includes/api/class-posts-controller.php` |
| `jetonomy_rest_prepare_reply`<br>_filter_ | Filter the REST response data for a single reply. | `response, reply` | `includes/api/class-replies-controller.php` |
| `jetonomy_rest_prepare_space`<br>_filter_ | Filter the REST response data for a single space. | `response, space` | `includes/api/class-spaces-controller.php` |
| `jetonomy_rest_prepare_user`<br>_filter_ | Filter the REST response data for a single user. | `response, user` | `includes/api/class-users-controller.php` |

## Integrations

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_automator_space_options_limit`<br>_filter_ ·_Pro_ | Filter the number of spaces offered in the Uncanny Automator dropdowns (default 500). | - | `includes/integrations/class-automator-integration.php` |
| `jetonomy_client_ip`<br>_filter_ | Final resolved client IP. | `ip, remote_addr` | `includes/functions.php` |
| `jetonomy_companions`<br>_filter_ | Filter the Wbcom stack companion catalog. | - | `includes/integrations/class-companion-registry.php` |

## Other

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_external_registration_url`<br>_filter_ | The URL of the site's own registration page, used by the Register link on the login card. Detected from WordPress and User Registration; return `''` to keep Jetonomy's inline form. Since 2.1.0. | `string $url` | `includes/functions.php` |
| `jetonomy_author_can_reveal`<br>_filter_ | Whether the current viewer may see the real author of an anonymous post/reply. Free always returns `false` - anonymous stays masked for everyone. Pro's Anonymous Posting extension grants an explicit-reveal context to site admins only. Since 1.7.0. | `can_reveal, object, viewer_id` | `includes/class-author.php` |
| `jetonomy_share_networks`<br>_filter_ | The networks in a topic's Share menu, after Copy link. Each entry is `[ 'id' => 'bluesky', 'label' => 'Bluesky', 'url' => 'https://bsky.app/intent/compose?text={title}%20{url}', 'icon' => 'bluesky' ]`; `{url}` and `{title}` are filled with the encoded topic address and title. Entries without an id, a label or an `https://` URL are dropped. `icon` is x, facebook, linkedin or bluesky; anything else shows the link glyph. Defaults: X, Facebook, LinkedIn, Bluesky. Since 2.2.0. | `networks` | `includes/functions.php` |
| `jetonomy_composer_toolbar`<br>_action_ | Fires inside the composer toolbar, after the built-in formatting buttons. | - | `templates/partials/composer.php` |
| `jetonomy_cron_batch_size`<br>_filter_ | - | - | `includes/class-cron.php` |
| `jetonomy_erase_batch_size`<br>_filter_ ·_Pro_ | Filter the batch size used by the GDPR personal-data eraser (default 1000). | - | `includes/class-privacy.php` |
| `jetonomy_finished_action_retention_days`<br>_filter_ | Days a finished Jetonomy background job is kept before Jetonomy deletes it with its log rows (default 7). Only the `jetonomy` group is touched. Since 2.1.0. See [Background Jobs](./30-background-jobs.md). | `days` | `includes/class-queue.php` |
| `jetonomy_footer_text`<br>_filter_ | Filter the footer text used by Jetonomy-rendered surfaces. | `text` | `includes/functions.php` |
| `jetonomy_home_welcome_heading`<br>_filter_ | - | - | `templates/views/home.php` |
| `jetonomy_home_welcome_subheading`<br>_filter_ | - | - | `templates/views/home.php` |
| `jetonomy_import_wpforo_guest_group`<br>_filter_ | - | `guest_group` | `includes/import/class-wpforo-importer.php` |
| `jetonomy_importers`<br>_filter_ | - | `importers` | `includes/import/class-import-manager.php` |
| `jetonomy_leaderboard_items`<br>_filter_ | Lets host plugins enrich each row with cross-engine totals (badge count, level name, alternate currency) without a second REST round-trip. | - | `includes/api/class-leaderboards-controller.php` |
| `jetonomy_learnomy_max_levels`<br>_filter_ ·_Pro_ | - | - | `includes/adapters/class-learnomy-adapter.php` |
| `jetonomy_link_preview_cache_ttl`<br>_filter_ | - | `ttl` | `includes/services/links/class-preview-service.php` |
| `jetonomy_link_preview_data`<br>_filter_ | - | `data, url` | `includes/services/links/class-preview-service.php` |
| `jetonomy_link_preview_providers`<br>_filter_ | - | `providers` | `includes/services/links/class-preview-service.php` |
| `jetonomy_link_preview_user_agent`<br>_filter_ | - | `ua` | `includes/services/links/class-html-fetcher.php` |
| `jetonomy_oembed_response`<br>_filter_ | Filter the oEmbed response payload for a Jetonomy thread. | `response, post` | `includes/api/class-oembed-controller.php` |
| `jetonomy_orphan_purge_batch_seconds`<br>_filter_ | Filter the wall-clock budget (default 15) one `wp jetonomy privacy purge-orphans` slice may run before stopping cleanly at a user boundary. | `seconds` | `includes/class-privacy-backfill.php` |
| `jetonomy_privacy_orphan_columns`<br>_filter_ | Filter the `(table, column, where)` discovery targets scanned for orphaned user ids; Pro adds its own `jt_pro_*` columns here rather than shipping a parallel sweeper. | `columns` | `includes/class-privacy-backfill.php` |
| `jetonomy_purge_orphan_user`<br>_action_ | Purge every trace of a user id that no longer exists. Fired per orphaned id by `wp jetonomy privacy purge-orphans`; free's and Pro's `Privacy::on_user_delete()` both listen, so it reuses the real delete path. | `user_id` | `includes/class-privacy-backfill.php` |
| `jetonomy_recurring_jobs`<br>_filter_ | Every recurring job of the Jetonomy family: hook => interval in seconds, or `array( interval, first delay )`. Pro and add-ons register through `\Jetonomy\Queue::recurring()`. Since 2.1.0. See [Background Jobs](./30-background-jobs.md). | `jobs` | `includes/class-cron.php` |
| `jetonomy_search_filters`<br>_action_ | - | - | `templates/views/search.php` |
| `jetonomy_show_community_nav`<br>_filter_ | Filter whether to show the Jetonomy community navigation bar. | `show` | `templates/partials/header.php` |
| `jetonomy_theme_dark_tokens`<br>_filter_ | Return an empty array to disable the dark override. | `tokens` | `includes/integrations/class-theme-integration.php` |
| `jetonomy_theme_light_tokens`<br>_filter_ | Return an empty array to disable the light override. | `tokens` | `includes/integrations/class-theme-integration.php` |
| `jetonomy_user_pending_verification`<br>_action_ | - | `user_id` | `includes/api/class-auth-controller.php` |
| `jetonomy_user_registered`<br>_action_ | - | `user_id` | `includes/api/class-auth-controller.php` |
| `jetonomy_verification_reminder_sent`<br>_action_ | Fires after a verification reminder email is dispatched. | `user_id, user` | `includes/notifications/class-verification-reminder.php` |

## Helpers added in 2.2.0

Functions and classes a theme or add-on can call. All live in the `Jetonomy` namespace and are safe to call on every request.

| Name | What it does |
|---|---|
| `Jetonomy\Notifications\Message_Composer::compose( $row )` | Rebuilds a notification sentence from the stored row in the reader's language. Rows it cannot rebuild keep their stored message. An add-on notification type is composed through the `jetonomy_notification_message` filter. `apply( $rows )` does a whole page. |
| `Jetonomy\in_user_locale( $user_id, $fn )` | Runs a callback in a member's own language and restores the previous language afterwards, even if the callback throws. Use it for any text addressed to one member (an email, a push body, a digest). |
| `Jetonomy\upper_first( $text )` | Upper-cases the first letter of a phrase in any alphabet, for owner-renamed labels and translations. Plain `ucfirst()` does nothing for "élite". |
| `Jetonomy\day_bounds_utc( $ymd )` | The start and end of a calendar day in the site's display timezone, as UTC datetimes ready for a `WHERE created_at BETWEEN` clause. Blank means today. |
| `Jetonomy\display_time_sql( $column )` | An SQL expression for the display-timezone calendar day of a UTC column, for `GROUP BY` day buckets. It uses one offset for the whole range, so rows within an hour of midnight in a week with a daylight-saving change can land on the neighbouring day. |
| `Jetonomy\Follow_All_Spaces::start( $user_id, $category_id )` | Queues the follow-all-spaces job for a member. The same job runs behind the Subscriptions page button, the Users screen row action, `POST /subscriptions/follow-all-spaces` and `wp jetonomy follow-all-spaces`. |


## Pro

Pro-only hooks (marked _Pro_ above and listed below) fire from the Jetonomy Pro extensions, and only when the corresponding extension is active. Each hook's source extension is noted in the Source column.

| Hook | What it does | Args | Source |
|---|---|---|---|
| `jetonomy_pro_ai_all_providers_failed`<br>_action_ ·_Pro_ | - | `$feature, $exception` | `includes/extensions/ai/class-spam-detector.php` |
| `jetonomy_pro_ai_review_batch_cap`<br>_filter_ ·_Pro_ | Filter the maximum number of items inspected per content type (posts and replies are each capped at this) per sweep. | - | `includes/extensions/ai/class-batch-reviewer.php` |
| `jetonomy_pro_ai_review_chunk_size`<br>_filter_ ·_Pro_ | Filter how many items are classified per model call. | - | `includes/extensions/ai/class-batch-reviewer.php` |
| `jetonomy_pro_ai_review_interval`<br>_filter_ ·_Pro_ | Filter the batch review interval in seconds. | - | `includes/extensions/ai/class-batch-reviewer.php` |
| `jetonomy_pro_ai_suggestions_only_unanswered`<br>_filter_ ·_Pro_ | - | - | `includes/extensions/ai/class-suggester.php` |
| `jetonomy_pro_ai_summary_heading`<br>_filter_ ·_Pro_ | - | - | `includes/extensions/ai/class-summarizer.php` |
| `jetonomy_pro_analytics_dual_path_verify`<br>_filter_ ·_Pro_ | Dual-path verification is an internal diagnostics tool (direct query vs. | - | `includes/extensions/analytics/views/dashboard.php` |
| `jetonomy_pro_conversation_archived`<br>_action_ ·_Pro_ | Fires after a conversation is archived or unarchived. | - | `includes/extensions/private-messaging/class-extension.php` |
| `jetonomy_pro_conversation_blocked`<br>_action_ ·_Pro_ | Fires after a user blocks or unblocks the other party in a direct conversation. | - | `includes/extensions/private-messaging/class-extension.php` |
| `jetonomy_pro_conversation_created`<br>_action_ ·_Pro_ | Fires after a new conversation is created. | `$conversation_id, $user_id, $participants` | `includes/extensions/private-messaging/class-extension.php` |
| `jetonomy_pro_conversation_left`<br>_action_ ·_Pro_ | Fires after a user leaves a group conversation. | - | `includes/extensions/private-messaging/class-extension.php` |
| `jetonomy_pro_conversation_purged`<br>_action_ ·_Pro_ | Fires after a site admin purges a conversation from wp-admin. | `conversation_id, admin_id` | `includes/extensions/private-messaging/class-admin-page.php` |
| `jetonomy_pro_dm_received`<br>_action_ ·_Pro_ | Counterpart to `jetonomy_pro_message_sent`. | - | `includes/extensions/private-messaging/class-extension.php` |
| `jetonomy_pro_field_created`<br>_action_ ·_Pro_ | Fires after a custom field is created. | `$field_id, $context` | `includes/extensions/custom-fields/class-extension.php` |
| `jetonomy_pro_first_reaction`<br>_action_ ·_Pro_ | Fires the first time an object receives any reaction. | `$object_type, $object_id, $user_id` | `includes/extensions/reactions/class-extension.php` |
| `jetonomy_pro_message_sent`<br>_action_ ·_Pro_ | Fires after a message is sent. | `$message_id, $conversation_id, $sender_id` | `includes/extensions/private-messaging/class-extension.php` |
| `jetonomy_pro_poll_created`<br>_action_ ·_Pro_ | Fires after a poll is created. | `$poll_id, $post_id, $user_id` | `includes/extensions/polls/class-extension.php` |
| `jetonomy_pro_poll_deleted`<br>_action_ ·_Pro_ | A poll was deleted from the admin Polls screen (its votes and options went with it; it does not fire if the poll was already gone). Deleting a topic, which removes its poll too, fires `jetonomy_post_deleted` instead, so a listener that rewards polls should reverse on both. | `$poll_id, $post_id` | `includes/extensions/polls/class-extension.php` |
| `jetonomy_pro_push_send_seconds`<br>_filter_ ·_Pro_ | Seconds one web push run sends before queueing the rest. Default 15; lower it on a host with a short PHP time limit. Since 2.1.0. | `int $seconds` | `includes/extensions/web-push/class-extension.php` |
| `jetonomy_pro_reaction_icon_renderer`<br>_filter_ ·_Pro_ | Sites that want the SVG look can opt in via the filter below. | `$renderer, $slug, $size` | `includes/extensions/reactions/class-extension.php` |
| `jetonomy_pro_reaction_toggled`<br>_action_ ·_Pro_ | Fires after a reaction is toggled. | `$object_type, $object_id, $emoji, $user_id, $action` | `includes/extensions/reactions/class-extension.php` |
| `jetonomy_pro_webhook_timeout`<br>_filter_ ·_Pro_ | Seconds Jetonomy waits for a webhook endpoint to answer before the delivery counts as failed. Default 15; the value is kept at 1 or more. Since 2.1.0. | `int $seconds` | `includes/extensions/webhooks/class-extension.php` |
