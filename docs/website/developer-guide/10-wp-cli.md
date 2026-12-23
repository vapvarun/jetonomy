# WP-CLI

Jetonomy ships a full WP-CLI surface covering every core domain of the plugin: 16 command roots in the free plugin and 15 command roots in Jetonomy Pro, totalling 75+ subcommands across both plugins.

The 16 free roots are the 15 domain commands listed under [Free Commands](#free-commands) below (`category`, `space`, `post`, `reply`, `vote`, `flag`, `member`, `mod`, `notification`, `config`, `tag`, `user`, `privacy`, `scenario`, `content`), plus the standalone `qa-actions` command, documented under [Testing and QA Commands](#testing-and-qa-commands).

All free commands live under `wp jetonomy <subject> <subcommand>`.
All Pro commands live under `wp jetonomy-pro <subject> <subcommand>` (note the separate root - Pro commands require both plugins active).

Since 2.1.0 every id, count and number argument, Free and Pro, must be a whole number and every yes/no flag `true`/`false`, `1`/`0`, `yes`/`no` or `on`/`off` (any letter case; a bare flag is yes). Anything else stops the command with exit code 1 and names the argument, for example `--parent must be a whole number; got "abc".` A number outside the argument's range stops it the same way: ids must be 1 or more, flags where 0 means "none" (such as `--parent` or `--category`) 0 or more, and `--limit` 1 or more (`--parent must be 0 or more; got -1.`). Before 2.1.0 `--parent=abc` read as 0 and `--dry-run=false` still dry-ran.

On this local dev install you must prefix every `wp` call with `--path`:

```bash
wp --path="/path/to/wp" jetonomy space list
```

Customers running from their WordPress root directory can omit `--path`.

---

## Free Commands

### category

Manage top-level categories that group spaces.

| Subcommand | Description |
|------------|-------------|
| `create` | Create a new category |
| `list` | List all categories |
| `update <id>` | Update category fields |
| `delete <id>` | Delete a category |

**Flags - create:** `--name=<name>` `--slug=<slug>` `[--description=<text>]` `[--parent=<id>]` `[--format=<format>]`

**Flags - update:** `[--name=<name>]` `[--slug=<slug>]` `[--description=<text>]` `[--parent=<id>]` `[--sort=<order>]` `[--format=<format>]`

```bash
wp jetonomy category create --name="General" --slug=general
wp jetonomy category create --name="Support" --slug=support --parent=1
wp jetonomy category update 3 --name="Renamed" --sort=10
wp jetonomy category list --format=json
```

---

### space

Create and manage spaces (forums, Q&A boards, ideas boards, feeds).

| Subcommand | Description |
|------------|-------------|
| `create` | Create a new space |
| `list` | List spaces |
| `update <id>` | Update space settings |
| `delete <id>` | Remove a space. `--mode=transfer` (default) archives it and keeps every topic and reply; `--mode=purge` permanently destroys the space and all its content, and prompts first (`--yes` to skip). |
| `add-member` | Add a member to a space |
| `remove-member` | Remove a member from a space |

**Flags - create:** `--title=<title>` `--slug=<slug>` `--category=<id>` `[--description=<text>]` `[--type=<type>]` `[--visibility=<vis>]` `[--join-policy=<policy>]` `[--format=<format>]`

Types: `forum` (default), `qa`, `ideas`, `feed`. Visibility: `public`, `private`, `hidden`. Join policy: `open`, `approval`, `invite`.

**Flags - update:** All optional - `[--title=<title>]` `[--description=<text>]` `[--type=<type>]` `[--visibility=<vis>]` `[--join-policy=<policy>]` `[--status=<status>]` `[--format=<format>]`

```bash
wp jetonomy space create --title="General" --slug=general --category=1
wp jetonomy space create --title="Q&A" --slug=qa --category=1 --type=qa --visibility=private --join-policy=approval

# Archive a space and hand it to an administrator - nothing is deleted.
wp jetonomy space delete 5

# Permanently destroy a space and everything in it.
wp jetonomy space delete 5 --mode=purge --yes
wp jetonomy space update 5 --visibility=private
wp jetonomy space list --format=table
```

---

### post

Create and manage posts within spaces.

| Subcommand | Description |
|------------|-------------|
| `create` | Create a new post |
| `list` | List posts |
| `update <id>` | Update a post |
| `delete <id>` | Permanently delete a post, its replies and everything attached to them |

**Flags - create:** `--space=<id>` `--author=<id>` `--title=<title>` `--content=<content>` `[--status=<status>]` `[--slug=<slug>]` `[--format=<format>]`

Status values: `published` (default), `draft`.

**Flags - update:** `[--title=<title>]` `[--content=<content>]` `[--status=<status>]` `[--slug=<slug>]` `[--format=<format>]`

```bash
wp jetonomy post create --space=5 --author=3 --title="Hello" --content="First post"
wp jetonomy post create --space=5 --author=3 --title="Draft" --content="..." --status=draft
wp jetonomy post update 42 --title="New title"
wp jetonomy post list --format=json
```

---

### reply

Create and manage replies on posts.

| Subcommand | Description |
|------------|-------------|
| `create` | Create a reply |
| `delete <id>` | Permanently delete a reply and its votes, flags and notifications. Replies nested under it stay |
| `accept` | Mark a reply as the accepted answer. Same result as `POST /replies/{id}/accept`: the reply is flagged accepted, the question is resolved, the answerer is notified and earns reputation. Q&A spaces only |
| `unaccept` | Clear the accepted answer. Same result as `DELETE /replies/{id}/accept`: the question returns to unresolved and the acceptance reputation is revoked |

**Flags - create:** `--post=<id>` `--author=<id>` `--content=<content>` `[--parent=<id>]` `[--status=<status>]` `[--format=<format>]`

**Flags - accept / unaccept:** `--post=<id>` `--reply=<id>` `[--format=<format>]`. The reply must belong to that post. Add the global `--user=<id>` to record who accepted; the answerer earns nothing when accepting their own reply.

```bash
wp jetonomy reply create --post=42 --author=3 --content="Great idea"
wp jetonomy reply create --post=42 --author=3 --content="Nested reply" --parent=17
wp jetonomy reply accept --post=42 --reply=17 --user=1
wp jetonomy reply unaccept --post=42 --reply=17 --user=1
```

---

### tag

Manage post tags.

| Subcommand | Description |
|------------|-------------|
| `create` | Create a tag |
| `list` | List all tags |
| `update <id>` | Update a tag |
| `delete <id>` | Delete a tag |
| `get-by-slug` | Fetch a tag by its slug |
| `attach` | Attach a tag to a post |
| `detach` | Detach a tag from a post |
| `list-for-post` | List tags on a specific post |

**Flags - create:** `--name=<name>` `[--format=<format>]`

**Flags - get-by-slug:** `--slug=<slug>` `[--format=<format>]`

**Flags - attach / detach:** `--post=<id>` `--tag=<id>` `[--format=<format>]`

**Flags - list-for-post:** `--post=<id>` `[--format=<format>]` `[--fields=<fields>]`

```bash
wp jetonomy tag create --name="announcement"
wp jetonomy tag attach --post=42 --tag=7
wp jetonomy tag detach --post=42 --tag=7
wp jetonomy tag list-for-post --post=42
```

---

### user

Manage community users - ban/unban, trust levels, profiles, and reputation.

| Subcommand | Description |
|------------|-------------|
| `create` | Create a new WordPress + Jetonomy user |
| `ban <id>` | Ban a user site-wide |
| `unban <id>` | Remove a site-wide ban |
| `promote <id>` | Increase a user's trust level by one step |
| `demote <id>` | Decrease a user's trust level by one step |
| `set-trust <id>` | Set a user's trust level to an exact value (0-5) |
| `get-trust <id>` | Read a user's current trust level |
| `update-profile <id>` | Update display name, bio, or avatar URL |
| `adjust-reputation <id>` | Add or subtract reputation points |

**Flags - create:** `--login=<login>` `--email=<email>` `[--password=<pw>]` `[--role=<role>]` `[--trust-level=<0-5>]` `[--display-name=<name>]` `[--format=<format>]`

**Flags - set-trust:** `--level=<0-5>` `[--format=<format>]`

**Flags - update-profile:** `[--display-name=<name>]` `[--bio=<bio>]` `[--avatar-url=<url>]` `[--format=<format>]`

**Flags - adjust-reputation:** `--delta=<int>` (use negative values to subtract) `[--format=<format>]`

```bash
wp jetonomy user create --login=alice --email=alice@example.com
wp jetonomy user create --login=mod1 --email=m1@ex.com --trust-level=4 --role=editor
wp jetonomy user set-trust 42 --level=3
wp jetonomy user adjust-reputation 42 --delta=25
wp jetonomy user adjust-reputation 42 --delta=-10
wp jetonomy user update-profile 42 --bio="Hello world" --avatar-url="https://example.com/a.png"
```

---

### member

Manage space membership - join, leave, and role assignment.

| Subcommand | Description |
|------------|-------------|
| `add` | Add a user to a space (admin shortcut) |
| `remove` | Remove a user from a space |
| `promote` | Promote a member to moderator |
| `demote` | Demote a member from moderator |
| `join` | Record a user joining a space (respects join policy) |
| `leave` | Record a user leaving a space |
| `set-role` | Set a member's role directly |
| `is-member` | Check whether a user is a member |

Note: `--by` is used for the user ID in all subcommands because `--user` is a reserved WP-CLI global flag.

**Flags - join:** `--space=<id>` `--by=<user_id>` `[--role=<role>]` `[--format=<format>]`

**Flags - set-role:** `--space=<id>` `--by=<user_id>` `--role=<role>` `[--format=<format>]`

**Flags - is-member:** `--space=<id>` `--by=<user_id>` `[--format=<format>]`

```bash
wp jetonomy member join --space=15 --by=4
wp jetonomy member join --space=15 --by=4 --role=moderator
wp jetonomy member set-role --space=15 --by=4 --role=moderator
wp jetonomy member leave --space=15 --by=4
wp jetonomy member is-member --space=15 --by=4
```

---

### vote

Cast and inspect votes on posts and replies.

| Subcommand | Description |
|------------|-------------|
| `create` | Cast a vote (upvote or downvote) |
| `delete` | Retract a vote |
| `list` | List votes on a post or reply |
| `cast` | Alias for create with explicit flags |

Note: `--voter` is used for the voter's user ID because `--user` is a reserved WP-CLI global flag.

**Flags - cast:** `--voter=<id>` `--type=<type>` `--id=<id>` `--value=<value>` `[--format=<format>]`

Type: `post` or `reply`. Value: `1` (upvote) or `-1` (downvote).

```bash
wp jetonomy vote cast --voter=3 --type=post --id=42 --value=1
wp jetonomy vote cast --voter=3 --type=reply --id=17 --value=-1
```

---

### flag

Create and manage content flags (user reports).

| Subcommand | Description |
|------------|-------------|
| `list` | List flags (filterable by status) |
| `resolve` | Resolve or dismiss a flag |
| `create` | File a new flag against a post or reply |

Note: `--reporter` is used for the reporting user ID because `--user` is reserved.

**Flags - create:** `--type=<type>` `--id=<id>` `--reporter=<id>` `--reason=<reason>` `[--description=<description>]` `[--format=<format>]`

Type: `post` or `reply`. Reason values: `spam`, `harassment`, `off-topic`, `other`.

```bash
wp jetonomy flag create --type=post --id=42 --reporter=3 --reason=spam
wp jetonomy flag create --type=reply --id=17 --reporter=3 --reason=harassment --description="Context here"
wp jetonomy flag list --format=json
```

---

### notification

Trigger and inspect notifications.

| Subcommand | Description |
|------------|-------------|
| `send` | Trigger a notification event |
| `list` | List notifications for a user |
| `trigger` | Alias for send with explicit flags |
| `mark-read` | Mark notifications as read for a user |

Note: `--to` is used for the recipient user ID because `--user` is reserved.

**Flags - trigger:** `--type=<type>` `--to=<user_id>` `--actor=<user_id>` `--object-type=<type>` `--object-id=<id>` `--message=<text>` `[--format=<format>]`

**Flags - list:** `--to=<user_id>` `[--limit=<n>]` `[--offset=<n>]` `[--fields=<fields>]` `[--format=<format>]`

```bash
wp jetonomy notification trigger --type=reply_to_post --to=1 --actor=2 --object-type=post --object-id=5 --message="Someone replied"
wp jetonomy notification list --to=1
wp jetonomy notification list --to=1 --limit=5 --format=json
```

---

### config

Read and write Jetonomy settings using dotted key paths.

| Subcommand | Description |
|------------|-------------|
| `get` | Read a setting value |
| `set` | Write a setting value |
| `list` | List all settings |
| `reset` | Reset a single key to its default |
| `reset-all` | Reset all settings to defaults |
| `reset-role-caps` | Put every role's Jetonomy capabilities back to the defaults (not reachable over REST: an app token must not edit who holds moderate or manage caps) |
| `keys` | List available keys under a parent path |

**Flags - get:** `[--key=<dotted_path>]` `[--format=<format>]`

**Flags - set:** `--key=<dotted_path>` `--value=<value>` `[--format=<format>]`

**Flags - keys:** `[--key=<parent_path>]` `[--format=<format>]` `[--fields=<fields>]`

```bash
wp jetonomy config get --key=trust_thresholds.1.posts
wp jetonomy config get --key=rate_limits --format=json
wp jetonomy config set --key=trust_thresholds.1.posts --value=7
wp jetonomy config set --key=notification_defaults.mention.email --value=false
wp jetonomy config set --key=accent_color --value='#336699'
wp jetonomy config keys --key=trust_thresholds
wp jetonomy config list
```

Since 2.1.0, `set` writes through the same sanitizer as Jetonomy > Settings and `POST /jetonomy/v1/admin/settings`. Only registered settings can be set (the keys `GET /admin/settings` lists); any other key fails with `jetonomy_unknown_setting`, and a value outside the key's schema (an unknown provider, a colour that is not a hex code) fails with `rest_invalid_param`. Both exit non-zero and change nothing. So does a value the sanitizer refuses and keeps the old one for (an address that is not http or https, a trust level that does not exist, or `remove_data_on_uninstall` without `--user=<an administrator>`): the error says why. A JSON array or object string is decoded, so `--value='{"posts":7}'` sets a whole block. Text settings keep a numeric-looking value as text. The same caps as the REST route apply: text 1,000 characters, a list 50 items (20 for `sidebar_widgets`), and a number its settings-screen range (`captcha_score_threshold` 0.1 to 0.9). On/off values take `true`/`false` or `1`/`0` in any letter case; a number takes digits only, so `--value=5abc` or `--value=false` on a number key fails instead of storing 5 or 0.

---

### mod

Advanced moderation actions: bans, flag management, and content decisions.

| Subcommand | Description |
|------------|-------------|
| `approve` | Approve flagged content |
| `spam` | Mark content as spam |
| `trash` | Trash content |
| `flags` | List flags with optional status filter |
| `resolve` | Resolve or dismiss a flag |
| `ban` | Ban a user (site-wide or space-scoped) |
| `unban` | Lift a ban |
| `is-banned` | Check whether a user is banned |

Note: `--target` is used for the affected user and `--issuer` for the moderator, avoiding the reserved `--user` flag.

**Flags - flags:** `[--status=<status>]` `[--format=<format>]` `[--fields=<fields>]`

Status values: `valid`, `dismissed`.

**Flags - resolve:** `--resolver=<user_id>` `--decision=<decision>` `[--format=<format>]`

**Flags - ban:** `--target=<user_id>` `--issuer=<user_id>` `[--type=<type>]` `[--space=<id>]` `[--reason=<text>]` `[--expires=<datetime>]` `[--format=<format>]`

**Flags - is-banned:** `--target=<user_id>` `[--space=<id>]` `[--format=<format>]`

```bash
wp jetonomy mod flags --status=valid
wp jetonomy mod resolve 42 --resolver=1 --decision=valid
wp jetonomy mod resolve 17 --resolver=1 --decision=dismissed
wp jetonomy mod ban --target=5 --issuer=1 --reason="spam"
wp jetonomy mod ban --target=5 --issuer=1 --type=space_ban --space=3
wp jetonomy mod ban --target=5 --issuer=1 --type=silence --expires="2026-05-01 00:00:00"
wp jetonomy mod unban 5
wp jetonomy mod is-banned --target=5 --space=3
```

---

### privacy

Find and remediate orphaned user data - rows still pointing at WordPress accounts that no longer exist. Use this for GDPR cleanup of data left behind by accounts deleted before Jetonomy 1.7.1, when neither the user-delete path nor the multisite removal hooks purged every Jetonomy table (notably raw AI prompt/response logs).

| Subcommand | Description |
|------------|-------------|
| `scan` | Report orphaned user data (read-only) |
| `purge-orphans` | Purge all data belonging to accounts that no longer exist |

`scan` is read-only. It lists each `(table, column)` still holding rows whose user id is absent from `wp_users`, plus the total orphan row and account counts. Rows with user id `0` are never reported - `0` is the anonymized/system sentinel that the eraser and delete path deliberately leave behind.

`purge-orphans` replays the live user-deletion path (it fires the `jetonomy_purge_orphan_user` action, the same one free and Pro already listen to via `on_user_delete()`), so denormalized counters are recomputed and caches busted exactly as a real deletion would - there is no second, drift-prone cleanup list. It is idempotent: purging an orphan removes the rows that made it discoverable, so a second run finds nothing and does nothing. Run `--dry-run` first to preview what would be removed. On multisite it cleans the current site's tables; pass `--url=<site>` per site to sweep a network.

**Flags - scan:** `[--format=<format>]`

Format values: `table` (default), `json`, `csv`.

**Flags - purge-orphans:** `[--dry-run]` (report what would be removed without removing anything) `[--format=<format>]`

Format values: `table` (default), `json`.

```bash
wp jetonomy privacy scan
wp jetonomy privacy scan --format=json
wp jetonomy privacy purge-orphans --dry-run
wp jetonomy privacy purge-orphans
```

---

### scenario

Run end-to-end PHP scenarios that exercise full user journeys against the live database.

| Subcommand | Description |
|------------|-------------|
| `run <name>` | Run a named scenario |
| `list` | List all available scenarios |

**Flags - run:** `[--cleanup]` (roll back all data created by the scenario) `[--format=<format>]`

**Flags - list:** `[--format=<format>]` `[--fields=<fields>]`

Bundled scenarios: `basic-forum-flow`, `notification-delivery-sweep`, `multi-user-voting-thread`, `moderation-lifecycle`, `space-member-journey`.

```bash
wp jetonomy scenario list
wp jetonomy scenario list --format=json
wp jetonomy scenario run basic-forum-flow
wp jetonomy scenario run notification-delivery-sweep --cleanup
wp jetonomy scenario run multi-user-voting-thread --format=json
```

---

### content

Maintenance for the plain-text copy Jetonomy keeps of every post and reply body. That copy is what full-text search reads, so a stale one means search misses content that is really there.

Rows written before 1.9.5 can carry a stale copy if their body contains an HTML entity or more than one block. Both subcommands are safe to run on a live site.

| Subcommand | Description |
|------------|-------------|
| `scan-plain` | Report how many rows carry a stale plain copy. Changes nothing. |
| `backfill-plain` | Recompute the stale copies. Resumable and idempotent. |

**Flags - both:** `[--seconds=<seconds>]` (wall-clock budget for one pass, default 15) `[--format=<format>]`

`backfill-plain` works in timed passes rather than one long transaction, so it will not hold the database or exhaust memory on a large community. Each pass stores its cursor and reports whether it finished; run it again until `done` reports true. Re-running after completion is a no-op, because rows that already match are skipped rather than rewritten.

```bash
# See how much is stale before changing anything
wp jetonomy content scan-plain
wp jetonomy content scan-plain --format=json

# Fix it, in passes, until done reports true
wp jetonomy content backfill-plain
wp jetonomy content backfill-plain --seconds=60
```

### Maintenance commands

Five commands keep the community's stored numbers and rules in step. They take no id, and the yes/no flags follow the same rule as every other command.

| Command | Description |
|---------|-------------|
| `recount` | Rebuild the stored counts and scores from the real rows: each topic's reply count, each space's topic and member counts, each member's topic and reply counts, and the vote scores of topics and replies. `--type=<type>` limits it to `posts`, `spaces`, `votes` or `users` (default `all`). Prints the number of rows it changed for each step. |
| `trust-evaluate` | Work out every member's trust level and promote those who now qualify. Levels never go down on their own. Prints how many profiles it checked and how many members it promoted. `--dry-run` reports how many would be promoted (a count, not a list) and changes nothing. |
| `repair-handles` | Replace public handles that are an email address in slug form (`jane-example-com`) with a non-email handle, and a display name that is the same email. Use it on a site where members log in with their email. `--dry-run` lists every change and writes nothing; run it first. Runs in the background in slices, covers the whole network on multisite, and is never run for you on update. Old profile links and `@mentions` of the old handle stop resolving. |
| `follow-all-spaces` | Make one member follow every space they can read (2.2.0). `--member=<id\|login\|email>` is required (`--user` is a WP-CLI global); `--category=<id>` limits it to one category; `--dry-run` counts and changes nothing. Queued in the background in slices of 200, skips spaces already followed, sends no notifications. |
| `flush-rules` | Flush and regenerate WordPress's rewrite rules (the same as saving Settings > Permalinks), for forum addresses that return a not-found page. |
| `backfill-activity` | Add the missing activity-log entries for published topics, replies and space joins that exist but were never logged (after installing the activity tracker, or after a migration). Skips what is already logged, so running it twice adds nothing new. |

```bash
wp jetonomy recount --type=posts
wp jetonomy trust-evaluate --dry-run
wp jetonomy flush-rules
wp jetonomy backfill-activity
```

### demo-seed / demo-cleanup

Load or remove the sample community: about 20 members, 4 categories, 17 spaces, about 110 topics and their replies, votes, accepted answers and pending flags, plus Pro reactions, polls and DM threads when Jetonomy Pro is active. No email goes to the demo members. Only the rows the seeder records are removed, plus anything posted inside the demo spaces: when your own topics or replies are in one, `demo-cleanup` asks first (`--yes` answers it). The Dashboard's **Demo Data** card and `POST`/`DELETE /jetonomy/v1/admin/demo-data` run the same code.

| Command | Description |
|---------|-------------|
| `demo-seed` | Seed the demo community. Stops if demo data already exists. |
| `demo-seed --force` | Replace the existing demo data with a fresh set. |
| `demo-seed --model --force` | Development only: empty ALL Jetonomy content first, then seed. Refused on production environments. |
| `demo-cleanup` | Remove the demo data. Asks first when your own topics or replies are inside the demo spaces. |
| `demo-cleanup --yes` | Remove without asking; your topics and replies inside demo spaces go too. |

```bash
wp jetonomy demo-seed
wp jetonomy demo-seed --force
wp jetonomy demo-cleanup
```

---

## Pro Commands

Pro commands use `wp jetonomy-pro` as the top-level namespace. Every Pro subcommand requires both Jetonomy (free) and Jetonomy Pro to be active.

---

### extension

Enable, disable, and inspect Pro extensions.

| Subcommand | Description |
|------------|-------------|
| `list` | List all extensions and their current state |
| `enable <id>` | Enable an extension, as the Extensions screen does: it sets up the extension's tables, and its pages work from the next page load (since 2.2.2) |
| `disable <id>` | Disable an extension and cancel its background jobs; its pages stop resolving from the next page load (since 2.2.2) |
| `status <id>` | Show status for a single extension |

```bash
wp jetonomy-pro extension list
wp jetonomy-pro extension list --format=json
wp jetonomy-pro extension enable private-messaging
wp jetonomy-pro extension disable polls
wp jetonomy-pro extension status webhooks
```

---

### fields

Manage Custom Fields definitions and values.

| Subcommand | Description |
|------------|-------------|
| `list` | List custom field definitions (`[--applies-to=post\|user]`) |
| `get <key>` | Show one field definition |
| `create` | Define a new custom field |
| `update <key>` | Change an existing field definition |
| `delete <key>` | Delete a field and every value stored for it (hard delete; the wp-admin Disable keeps them) |
| `get-post-fields --post=<id>` | Read a topic's field values |
| `set-post-field --post=<id>` | Write a topic's field value |
| `get-user-fields --for=<user-id>` | Read a member's field values |
| `set-user-field --for=<user-id>` | Write a member's field value |
| `backfill` | Rebuild the search index for existing topics' searchable field values |

**Flags - create:** `--key=<slug>` `--label=<text>` `--type=<type>` `--applies-to=<target>` `[--description=<text>]` `[--options=<csv>]` `[--required]` `[--default=<value>]` `[--format=<format>]`

Types: `text`, `textarea`, `number`, `email`, `url`, `select`, `checkbox`, `radio`, `date`. Applies-to: `post` or `user`.

```bash
wp jetonomy-pro fields create --key=company --label=Company --type=text --applies-to=user
wp jetonomy-pro fields create --key=priority --label=Priority --type=select --applies-to=post --options="low,medium,high"
wp jetonomy-pro fields list --format=json
wp jetonomy-pro fields delete company
```

---

### white-label

Manage White Label branding (wp-admin brand name, admin menu label and icon, admin footer text).

| Subcommand | Description |
|------------|-------------|
| `get` | Show the current branding settings |
| `update` | Update one or more fields: `--community-name`, `--footer-text`, `--admin-label`, `--admin-icon` |
| `reset` | Delete the branding option so defaults apply |
| `preview` | Show the branding values as wp-admin renders them |
| `export` | Write the settings to JSON (`--to=<file_path>` for a file) |
| `import` | Load a JSON payload written by `export` |

```bash
wp jetonomy-pro white-label get
wp jetonomy-pro white-label update --community-name="Acme Community" --admin-label="Community"
wp jetonomy-pro white-label export --to=/tmp/branding.json
```

---

### reactions

Manage emoji reactions on posts and replies.

| Subcommand | Description |
|------------|-------------|
| `list` | List all reactions on an object |
| `purge` | Remove all reactions from an object |
| `add` | Add a reaction from a user |
| `remove` | Remove a user's reaction |

Note: `--by` is used for the acting user, `--on-type` and `--on-id` for the target object.

**Flags - add / remove:** `--on-type=<type>` `--on-id=<id>` `--by=<user_id>` `--emoji=<slug>` `[--format=<format>]`

```bash
wp jetonomy-pro reactions add --on-type=post --on-id=12 --by=1 --emoji=thumbsup
wp jetonomy-pro reactions add --on-type=reply --on-id=45 --by=2 --emoji=heart
wp jetonomy-pro reactions list --on-type=post --on-id=12
wp jetonomy-pro reactions purge --on-type=post --on-id=12
```

---

### ai

Inspect and test the AI moderation / summarization provider.

| Subcommand | Description |
|------------|-------------|
| `test-provider <provider>` | Send a test prompt to a named provider |
| `clear-cache` | Purge the AI response cache |
| `export-usage` | Export AI API usage records |
| `status` | Show current provider health |
| `list-providers` | List all configured AI providers |
| `provider-status <provider>` | Show status for a specific provider |

**Flags - test-provider:** `[--prompt=<text>]` `[--format=<format>]`

```bash
wp jetonomy-pro ai status
wp jetonomy-pro ai list-providers --format=json
wp jetonomy-pro ai test-provider anthropic --prompt="Say hi"
wp jetonomy-pro ai clear-cache
wp jetonomy-pro ai export-usage --format=json
```

---

### advanced-moderation

Inspect and test automated moderation rules.

| Subcommand | Description |
|------------|-------------|
| `list-rules` | List all active moderation rules |
| `test-rule <id>` | Test a rule against sample content |

```bash
wp jetonomy-pro advanced-moderation list-rules
wp jetonomy-pro advanced-moderation list-rules --format=json
wp jetonomy-pro advanced-moderation test-rule 3
```

---

### custom-badges

Award and inspect custom reputation badges.

| Subcommand | Description |
|------------|-------------|
| `list` | List all badge definitions |
| `award` | Award a badge to a user |

**Flags - award:** `--badge=<id>` `--to=<user_id>` `[--format=<format>]`

```bash
wp jetonomy-pro custom-badges list
wp jetonomy-pro custom-badges award --badge=5 --to=42
```

---

### attachments

Maintain the files attached through the File Attachments extension. It must be enabled, or the command stops and says so.

| Subcommand | Description |
|------------|-------------|
| `lock-private` | Lock every existing file in a private or hidden space against direct addresses now, instead of on its first view. It writes the same deny-all `.htaccess` a page view would into each file's own `uploads/jetonomy/` folder, counts folders that are already locked without rewriting them, and never moves or deletes a file. Safe to run again. Prints the number of private spaces, files, files locked (or that would be), files already locked and files skipped (missing, or not uploaded by Jetonomy). |

**Flags - lock-private:** `[--dry-run]` (count what would be locked and write nothing) `[--batch=<n>]` (attachments read per query, default 200, at least 1)

```bash
wp jetonomy-pro attachments lock-private --dry-run
wp jetonomy-pro attachments lock-private
```

On nginx the `.htaccess` file has no effect; add the rule shown in [File Attachments](../pro-features/17-file-attachments.md).

---

### polls

Create and manage polls attached to posts.

| Subcommand | Description |
|------------|-------------|
| `list` | List polls |
| `close <id>` | Close a poll early |
| `create` | Create a poll on a post |
| `get <id>` | Get poll details and current results |
| `vote` | Cast a vote on a poll option |

Note: `--by` is used for the voter user ID because `--user` is reserved.

**Flags - create:** `--post=<id>` `--question=<text>` `--options=<csv>` `[--multiple]` `[--closes-at=<datetime>]` `[--format=<format>]`

**Flags - vote:** `--post=<id>` `--by=<user_id>` and the option index/id.

```bash
wp jetonomy-pro polls create --post=12 --question="Favourite colour?" --options="Red,Green,Blue"
wp jetonomy-pro polls create --post=12 --question="Pick many" --options="A,B,C" --multiple
wp jetonomy-pro polls get 4
wp jetonomy-pro polls close 4
```

---

### email-digest

Manage user email digest preferences and trigger sends.

| Subcommand | Description |
|------------|-------------|
| `send-now` | Send a digest immediately for a user |
| `export-digests` | Export digest records |
| `get-prefs` | Get a user's digest preferences |
| `set-prefs` | Update a user's digest preferences |

Note: `--for` is used for the target user ID because `--user` is reserved.

**Flags - get-prefs / send-now:** `--for=<user_id>` `[--format=<format>]`

**Flags - set-prefs:** `--for=<user_id>` `[--frequency=<frequency>]` `[--enabled]` `[--disabled]` `[--types=<csv>]` `[--format=<format>]`

Frequency values: `daily`, `weekly`, `off`.

```bash
wp jetonomy-pro email-digest get-prefs --for=1
wp jetonomy-pro email-digest set-prefs --for=1 --frequency=weekly --enabled
wp jetonomy-pro email-digest set-prefs --for=1 --frequency=off
wp jetonomy-pro email-digest send-now --for=1
```

---

### web-push

Manage browser push subscriptions and send push notifications.

| Subcommand | Description |
|------------|-------------|
| `send` | Send a push notification to a user |
| `list-subscriptions` | List a user's active push subscriptions |
| `subscribe` | Register a push subscription for a user |
| `unsubscribe` | Remove a push subscription |

Note: `--for` is used for the subscriber user ID, `--to` for the notification recipient.

**Flags - subscribe:** `--for=<user_id>` `--endpoint=<url>` `--p256dh=<key>` `--auth=<key>` `[--format=<format>]`

**Flags - unsubscribe:** `--for=<user_id>` `--endpoint=<url>` `[--format=<format>]`

```bash
wp jetonomy-pro web-push list-subscriptions --for=1
wp jetonomy-pro web-push send --to=1 --title="New reply" --body="Alice replied to your post"
```

---

### analytics

Export and report on community analytics.

| Subcommand | Description |
|------------|-------------|
| `export` | Export raw analytics data |
| `report` | Print a formatted summary report |
| `overview` | High-level stats for a date range |
| `top-spaces` | Rank spaces by activity for a period |

**Flags - overview:** `[--range=<range>]` `[--start=<date>]` `[--end=<date>]` `[--format=<format>]`

Range values: `7d`, `30d`, `90d`, `custom`. When using `custom`, provide `--start=YYYY-MM-DD` and `--end=YYYY-MM-DD`.

**Flags - top-spaces:** `[--range=<range>]` `[--limit=<n>]` `[--format=<format>]`

```bash
wp jetonomy-pro analytics overview --range=7d
wp jetonomy-pro analytics overview --range=custom --start=2026-03-01 --end=2026-03-15
wp jetonomy-pro analytics top-spaces --range=30d --limit=5
wp jetonomy-pro analytics export --range=30d --format=csv
```

---

### seo-pro

Generate SEO sitemaps for community content.

| Subcommand | Description |
|------------|-------------|
| `generate-sitemaps` | Rebuild all Jetonomy sitemaps |

```bash
wp jetonomy-pro seo-pro generate-sitemaps
```

---

### webhooks

Manage outbound webhook endpoints.

| Subcommand | Description |
|------------|-------------|
| `list` | List all registered webhooks |
| `test <id>` | Send a test ping to a webhook |
| `retry <id>` | Retry failed deliveries for a webhook |
| `create` | Register a new webhook |
| `update <id>` | Update webhook settings |

Note: `--target-url` is used instead of `--url` because WP-CLI reserves `--url` globally for multisite routing.

**Flags - create:** `--target-url=<url>` `--events=<csv>` `[--name=<text>]` `[--secret=<text>]` `[--description=<text>]` `[--disabled]` `[--include-private]` `[--format=<format>]`

Secret is auto-generated if omitted. Events are a comma-separated list of event slugs such as `post.created`, `reply.created`, `user.registered`.

**Flags - update:** `[--target-url=<url>]` `[--events=<csv>]` `[--name=<text>]` `[--description=<text>]` `[--include-private]` `[--exclude-private]` `[--format=<format>]`

A new webhook sends only events from public spaces. Add `--include-private` on `create` (or `update`) to also send events from private and hidden spaces; `--exclude-private` turns it off again.

```bash
wp jetonomy-pro webhooks list
wp jetonomy-pro webhooks create --target-url=https://example.com/hook --events=post.created,reply.created
wp jetonomy-pro webhooks create --target-url=https://example.com/hook --events=user.registered --disabled
wp jetonomy-pro webhooks test 3
wp jetonomy-pro webhooks retry 3
```

---

### messaging

Manage private message conversations.

| Subcommand | Description |
|------------|-------------|
| `export-conversations` | Export conversation records for a user |
| `purge-old` | Delete conversations older than a given age |
| `create-conversation` | Start a new private conversation |
| `send` | Send a message in an existing conversation |

Note: `--by` is the conversation initiator, `--with` is a comma-separated list of participant IDs, `--from` is the message sender.

**Flags - create-conversation:** `--by=<user_id>` `--with=<csv>` `[--title=<text>]` `[--type=<type>]` `[--message=<text>]` `[--format=<format>]`

**Flags - send:** `--conversation=<id>` `--from=<user_id>` `--content=<text>` `[--format=<format>]`

```bash
wp jetonomy-pro messaging create-conversation --by=1 --with=3,4
wp jetonomy-pro messaging create-conversation --by=1 --with=2 --message="Hi there"
wp jetonomy-pro messaging send --conversation=12 --from=1 --content="hello"
wp jetonomy-pro messaging export-conversations --by=1
```

---

### reply-by-email

Configure and test inbound reply-by-email processing.

| Subcommand | Description |
|------------|-------------|
| `configure` | Set SMTP / IMAP connection settings |
| `test-smtp` | Send a test email to verify outbound settings |

```bash
wp jetonomy-pro reply-by-email configure --host=mail.example.com --user=inbox@example.com
wp jetonomy-pro reply-by-email test-smtp
```

---

## Testing and QA Commands

These commands run the built-in quality assurance suites against a live WordPress + Jetonomy install. Run them before every release to catch regressions early.

### qa-actions (free)

Runs all four smoke-test phases in sequence and reports a pass/fail total. Takes no arguments.

| Phase | What it covers |
|-------|----------------|
| Phase 1 | REST round-trip tests (creates, reads, deletes via the REST API) |
| Phase 2 | Model unit tests (direct model-layer assertions) |
| Phase 3 | Pro extension tests (skipped automatically on free-only installs) |
| Phase 4 | Journey smoke tests (C1-C12 - full end-to-end user journeys) |

```bash
wp jetonomy qa-actions
```

Expected output when all tests pass:

```
--- Jetonomy Action Tests ---

Phase 1: REST Round-Trip Tests
...
Phase 4: Journey Smoke Tests (C1-C12)
...
  REST Tests:     42/42
  Model Tests:    58/58
  Pro Tests:      64/64
  Journey Tests:  46/46
  Total: 210/210 PASS
```

### scenario run (free)

Run a named end-to-end scenario against the live database. Use `--cleanup` to roll back all data the scenario creates.

```bash
# List available scenarios first
wp jetonomy scenario list

# Run a scenario and keep the data (useful for manual inspection after)
wp jetonomy scenario run basic-forum-flow

# Run and clean up all created data
wp jetonomy scenario run notification-delivery-sweep --cleanup
wp jetonomy scenario run moderation-lifecycle --cleanup
```

Scenarios are PHP classes under `includes/cli/scenarios/` and can be run directly by PHPUnit via `composer test:combo` if you prefer not to use a live database.
