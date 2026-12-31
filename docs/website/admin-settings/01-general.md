# General

The General settings tab is the first place to go after installation. It controls your community URL, pagination defaults, and who can read or participate.

## What You Will Learn

- How to change your community's base URL slug
- What the default space type setting controls
- How to set your community's display title
- How to configure pagination for posts and replies
- How the Public / Private access control works

![General settings](../images/admin-general.webp)

Go to **Jetonomy → Settings** to access these options. All changes take effect on save.

## Community Base URL

**Setting:** `base_slug`
**Default:** `community`
**Location:** General tab → Community URL section

This is the URL prefix for all Jetonomy pages on your site. With the default value, your community home is at `yoursite.com/community/`. Spaces live at `yoursite.com/community/s/space-name/`, and so on.

You can change this to any URL-safe string, for example `forum`, `hub`, or `discuss`. Jetonomy automatically flushes rewrite rules when you change the base URL and save settings.

**Old links keep working.** When you change the base URL, Jetonomy remembers the previous slug and sends a permanent (301) redirect from old addresses to the new ones, so `yoursite.com/community/s/general/` goes to `yoursite.com/forum/s/general/`. Bookmarks, shared links and search engines follow it without any setup on your part.

- The redirect only applies when nothing else on your site answers that address. If a real page or another plugin uses the old slug, that page keeps working and is not redirected.
- Only the most recent previous slug is redirected. If you rename twice, links using the first slug stop redirecting.
- Changing back to the old slug removes the redirect.

## Community Title

**Setting:** `community_title`
**Default:** empty (the field shows your Site Title as a hint)
**Location:** General tab → Community URL section

The display name of your community. It is the community name in the mobile app and the main heading at the top of the community home page. Set it to your brand or community name (for example "Acme Support Forum" or "The Builders Hub"). Left empty, the app shows your WordPress Site Title and the website shows "Community". This is a display label only - it does not change the base URL or any links.

## Default Space Type

**Setting:** `default_space_type`
**Default:** `forum`
**Options:** Forum, Q&A, Ideas, Feed

When you create a new space in the admin, this setting pre-fills the **Type** dropdown. It is a convenience setting only - you can always change the type on any individual space. It does not affect existing spaces.

Choose the type that best matches the primary purpose of your community:

- **Forum** - open discussion, replies sorted by date
- **Q&A** - questions and answers, accepted answers float to top
- **Ideas** - feature requests and votes, status workflow
- **Feed** - short-form cards, optional title, chronological feed

## Posts Per Page

**Setting:** `posts_per_page`
**Default:** `20`
**Location:** General tab → Pagination section

Controls how many posts appear per page in space listings and search results. A lower number is faster on large communities; a higher number reduces clicks for users who prefer scrolling. This value also controls how many additional posts load each time a member clicks **Load More** on a space listing.

> **Tip:** For communities with 10,000+ posts per space, keep this at 20 or lower. Higher values increase page load time and database query time proportionally.

## Replies Per Page

**Setting:** `replies_per_page`
**Default:** `30`
**Location:** General tab → Pagination section

Controls how many replies load per page inside a single post view. This value also controls how many additional replies load each time a member clicks **Load More** in a thread. Pagination starts at the oldest replies and works forward. Members can jump to the last page to see the most recent replies.

## Activity Log Retention

**Setting:** `activity_log_retention_days`
**Default:** `90`
**Range:** 1 to 3650 days
**Location:** General tab → Pagination section

How long activity log entries are kept before a daily prune removes them.

The activity log records who did what - posts created, content moderated, members banned - and it grows continuously on a busy community. Ninety days is enough for the usual purpose, which is answering "who changed this and when" about something recent.

Raise it if you need a longer audit trail for compliance. Lower it if the log table is large and you do not consult it - a shorter window keeps the table small, and the prune runs daily rather than in one large sweep.

Deleted entries cannot be recovered, so if you are lowering this substantially, export what you need first from **Jetonomy → Activity Log**.

## Terms of Service, Privacy Policy and Support URLs

**Settings:** `terms_url`, `privacy_url`, `support_url`
**Default:** empty
**Location:** General tab → Community Setup card

Links to your terms, privacy policy and a support page. They are shown to members **in the mobile app**: terms and privacy before they sign up, and all three under Settings > About. The support link appears only when you fill it in.

Leave them empty if you have none - the app simply omits them. If you publish an app, though, app store review generally expects both to be reachable from the sign-up screen, so filling these in is usually part of getting an app approved rather than an optional nicety.

These do not change anything on the web community, which follows whatever your WordPress theme and privacy settings already do.

## Abuse Contact Email

**Setting:** `abuse_contact_email`
**Default:** empty
**Location:** General tab → Community Setup card, below the Support URL

An email address where people can write to you about abuse. The mobile app shows it under Settings > Safety as **Report abuse**, which opens the member's mail app. App stores ask community apps for one.

Anyone using the app can read it, so use an address made for this rather than your own. Leave it empty and the row is hidden; Jetonomy never fills in the site admin's address for you.

## Guest Access (Public / Private)

**Setting:** `guest_read`
**Default:** Public (guest reading on)
**Location:** General tab → **Access Control** card

This is the single control that decides whether logged-out visitors can read your community. On the **Access Control** card it appears as two radio buttons - **Public community** and **Private community** - not a checkbox.

- **Public community** (default) - logged-out visitors can read all public spaces, posts, and member profiles. They see a prompt to log in when they try to vote, reply, or follow a space.
- **Private community** - every community page redirects guests to sign-in, and the REST API rejects unauthenticated requests. Choose this for members-only communities you do not want indexed by search engines.

> **Note:** Even in Public mode, anonymous posting is not supported. "Public" means read-only browsing for logged-out visitors. Visitors must always log in to post, reply, or vote.

This Public/Private toggle is the same `guest_read` setting documented in full - including exactly which pages stay reachable in Private mode and how the REST API behaves - on the [Access Control](07-access-control.md) page.

## Community as Homepage

**Setting:** `front_page`
**Default:** off
**Location:** General tab → Community Setup section

When enabled, visitors to your site root see the community home page instead of the WordPress front page. This takes precedence over the WordPress **Settings → Reading → Your homepage displays** setting. All community URLs, posts, pages, and feeds keep working unchanged.

## Front-end Space Creation

**Setting:** `frontend_space_creation_roles`
**Default:** empty (admin-only)
**Location:** General tab → Community Setup section

Controls which WordPress roles may create spaces from the front end at `/community/new-space/`. Tick any roles you trust to create spaces. Site administrators always qualify regardless of the selection. Leave every box unticked to keep front-end space creation admin-only.

## Require Email Verification

**Setting:** `require_email_verification`
**Default:** off
**Location:** General tab → Access section

When this is on, new members who register through Jetonomy's Login block receive a confirmation email immediately after sign-up. They cannot log in until they click the verification link in that email. Existing members are not affected - this setting applies only to accounts created after you enable it.

A follow-up reminder is sent automatically if the member has not confirmed within the configured window.

**Setting:** `verification_reminder_hours`
**Default:** `24`
**Location:** Stored in `jetonomy_settings['verification_reminder_hours']`
**Where to change it:** **Settings → Email**, in the "Email Sender" card - not on this General tab, even though the verification toggle it belongs to lives here.

This controls how many hours after registration the reminder email is sent (0 to 168). An empty field means the default of 24 and `0` turns the reminder off; a negative number is saved as 0 with a notice. The reminder is sent by Jetonomy's due-time background job (hook: `jetonomy_due_jobs`), which runs when a reminder is owed rather than on a fixed schedule. The email template can be customized on the **Settings → Email** screen under the "Verification reminder" row.

> **Note:** If you use a third-party registration flow (WooCommerce, Restrict Content Pro, LearnDash) instead of Jetonomy's Login block, those plugins handle their own email verification. This setting only applies to registrations that go through the Jetonomy Login block.

## Member Names

**Settings → General → Member names**

Choose how members are identified across the community:

- **Display name only** - e.g. "Alex Rivera" (the default; nothing changes).
- **Handle only** - e.g. "@alex-rivera".
- **Both** - e.g. "Alex Rivera @alex-rivera".

Why it matters: a display name is not unique - WordPress lets any number of accounts share one, so two members called "Alex Rivera" look identical on every post. A handle is the member's unique username, and is already what @mentions resolve against. Choose **Both** when you want readable names that can still be told apart. Even on "Display name only", two members who happen to share a name are automatically shown with their @handle so nobody is mistaken for someone else.

Members can never publish under a reserved name - "Administrator", "Support", "Moderator", your site's name and similar - whatever this setting is.

## Terminology

**Settings → General → Terminology**

Rename the built-in words your community uses. Each of the five nouns has a singular and a plural field:

| Default | Rename to (examples) |
|---|---|
| Space / Spaces | Group, Forum, Channel, Board |
| Topic / Topics | Thread, Question, Discussion |
| Reply / Replies | Comment, Answer, Response |
| Member / Members | Player, Student, Customer |
| Category / Categories | Board, Section |

The labels you type are shown exactly as entered, everywhere the community renders that noun - on the front end, on every wp-admin screen, in notifications and messages, and in the mobile app. Leave a field blank to keep the default.

A few words deliberately keep their default form:

- **Verbs.** Terminology renames nouns, so "Log in to reply" or "Be the first to reply" keep the verb even when Reply is renamed.
- **Space roles.** The roles inside a space (Viewer, Member, Moderator, Admin) are role names, not the community noun.
- **Block names in the editor.** Jetonomy's blocks keep their built-in names (for example "Trending Topics") in the block inserter, because those come from fixed block files. What the blocks show on the page follows your labels.
- **Developer-facing text.** REST API schema descriptions and the Abilities API keep the product's own terms.
- **Trust level names.** "Member" is also the name of trust level 1. It is a rank, not the community noun. Rename ranks under **Settings → Permissions → Trust level names**.
- **"Post" as a general word.** Screens that cover topics and replies together, such as "Posts" in the Activity log, keep the word "post".
- **Importer notes.** The bbPress and wpForo importers describe the source forum in that forum's own words, such as "forum" and "closed topic".
- **Data already saved.** Text stored before a rename, such as badge descriptions you wrote or past email subjects, is not rewritten.

**Labels change words, not web addresses.** The fixed parts of community URLs stay the same whatever you call things: `/s/` for a space, `/t/` for a topic, `/u/` for a profile, `/category/`, `/my-spaces/`, `/new-space/`, `/leaderboard/` and so on. Links members have bookmarked or shared keep working when you rename a noun, and every visible link text, heading and menu item uses your label. To change the first part of every address (for example `/community/` to `/lounges/`), use the **Community Base URL** setting above.

Note: a custom label bypasses translation, so on a non-English site an English custom label shows in English. Developers can override any label programmatically with the `jetonomy_label` filter (see the Developer Guide → Hooks Reference → Terminology).

## Deleting Spaces

**Settings → General → Deleting spaces**

Off by default. Controls whether **space admins** can permanently destroy a space and everything in it, or only archive it.

Archiving keeps every topic and reply and can be undone. Permanent deletion cannot. Because a space contains other members' contributions, permanent deletion stays restricted unless you deliberately allow it.

Site administrators can always do either, regardless of this setting. See [Removing a Space](../spaces-and-categories/01-creating-spaces.md#removing-a-space).

## Rebuild Counters

**Location:** Dashboard → Quick Actions, or via WP-CLI / REST API

Jetonomy stores denormalized counters (reply counts per post, post counts per space, member counts per space, vote scores) for performance. These counters are updated in real time on every write, but they can drift from true values after bulk database edits, server failures, or plugin imports.

Use **Rebuild Counters** to recalculate all denormalized values from the canonical tables.

**WP-CLI:**

```bash
wp --path="/path/to/wordpress" jetonomy recount
wp --path="/path/to/wordpress" jetonomy recount --type=posts   # posts only
wp --path="/path/to/wordpress" jetonomy recount --type=spaces  # spaces only
wp --path="/path/to/wordpress" jetonomy recount --type=votes   # votes only
wp --path="/path/to/wordpress" jetonomy recount --type=users   # user profile counters only
```

**REST API (site admin only):**

```
POST /jetonomy/v1/admin/recount
{ "type": "all" }
```

Valid `type` values: `all`, `posts`, `spaces`, `votes`, `users`. Omit or pass `all` to rebuild everything. The response reports how many rows were updated per step. On a large community (100,000+ posts), a full recount may take 10-60 seconds - run it during low-traffic hours.

> **Tip:** After running an import from bbPress, wpForo, or Asgaros, always run a full recount. The importers insert rows directly and skip the counter-update logic.

## Admin Bar Shortcut

All logged-in members see a **Community** menu in the WordPress admin bar. This menu links to the community home, your notification inbox, and your profile.

Members who have the `jetonomy_manage_spaces` or `manage_options` capability also see an admin sub-section with direct links to: Manage Spaces, Add New Space, Categories, Moderation Queue, Posts and Replies, and Settings.

The admin bar menu appears on both the public site and inside wp-admin, so you can jump from any page in the dashboard directly into the community and back.

## Settings Save Confirmations

After you click **Save Changes**, a confirmation banner appears at the top of the settings page. The banner stays visible until you dismiss it - it does not disappear automatically. This ensures you always have a clear signal that your changes were saved.

## What's Next?

Configure trust level thresholds and rate limits to control who can do what in your community.

[Permission Settings →](02-permissions.md)

## Related Pro Features

- [White Label](../pro-features/12-white-label.md) - replace Jetonomy branding with your own.
- [Analytics](../pro-features/06-analytics.md) - community health and engagement dashboard.
- [Webhooks](../pro-features/09-webhooks.md) - send community events to external services.
