---
title: "What's New in 2.2.2"
category: "whats-new"
order: 8
---

# What's New in 2.2.2

A demo community any site can show, category covers with a Cards layout, mature spaces, tags and sharing for the mobile app, forums that follow their BuddyPress group more closely, faster lists on large communities, and fixes to demo removal, the moderation queue, post types and the database check.

> **Note:** Jetonomy 2.2.2 and Jetonomy Pro 2.2.2 are released together. Jetonomy Pro 2.2.2 needs Jetonomy 2.2.2 or later, so update both at the same time.

## For your members

- **Tags and sharing in the app.** Topics in the mobile app show their tags, and a Share button sends the topic's link.
- **Follow from the app.** Members can follow a topic or a whole category from the app, the same as on the website.
- **Display name in the app.** Edit Profile in the app shows first name, last name and nickname, so a member who picks another display name can switch back to an earlier one.
- **Phone bottom bar.** The **+** stays visible while you are writing a new topic.
- **Search finds exact titles.** A title with words like "about" or "what", or a question mark at the end, is found when you search it.
- **Same-title topics.** Two topics with one title posted at the same moment each get their own address.
- **Search reads replies too.** A word that is only in an answer now brings up its topic, and the result opens at that reply. See [Search](../search-and-discovery/01-search-filters.md).
- **Similar topics stay listed.** The list no longer empties when a longer title has one word that does not match.
- **Leaderboard.** **This week** and **This month** rank members by the points they earned in that time.
- **Merged topics.** The old address of a merged topic opens the topic it was merged into.
- **On phones.** The Accept button shows its word, and the community menu shows its labels when BuddyNext supplies the bottom bar.
- **Connect-app page.** When the app is not enabled for your community, the page says so instead of showing a Connect button.

## For site owners

- **A demo community that reads like a real one.** The sample content is a general community: introductions, help questions with answers, show and tell, ideas, meetups and off-topic. Each sample space shows as last active when its newest post was, and the two sample hosts moderate every space. Importing it sends no email. See [Demo Content](../how-to/07-try-it-with-demo-content.md).
- **Removing the demo asks first.** If your own topics or replies sit inside a sample space, removing the demo tells you how many and asks before deleting them, on the Dashboard, in WP-CLI and over REST.
- **Category covers and a Cards layout.** Give any category or sub-category a cover image on **Jetonomy > Categories**. Settings > Appearance > **Subcategory Layout** > **Cards** shows a category's own spaces first, then a card per sub-category that opens its spaces in place, and gives category pages a cover banner. **Compact** stays the default, so your pages look the same after updating. See [Categories](../spaces-and-categories/00-categories.md).
- **Mature spaces.** In a space's settings, tick **Mature content**. The website shows the space as usual; the mobile app hides it, and its topics, until a member turns on mature content in the app's settings. See [Space Settings](../spaces-and-categories/04-space-settings.md).
- **Avatars.** Members without a profile picture show their initials again, not the Gravatar placeholder.
- **Appointed moderators.** A moderator appointed on a space's Members tab keeps the role even when an access rule let them in.
- **Moderation queue.** A reported reply waiting for approval shows how many open reports it has.
- **Why a post is held.** The queue says why a post waits for approval when its space reviews new posts, and the author's notice says the same, not only after AI review.
- **Access rules on a Public space.** The empty Access Rules tab now says that adding a role, capability, trust level or membership rule switches a Public space to Private.
- **Post types.** A topic always takes its space's post type, whichever way it was created, so the API can no longer store a blank or wrong type.
- **Database check.** On MariaDB and MySQL before 8.0.17, the check no longer rebuilds two invite-link columns on every run.
- **Database check on WordPress 6.7 and 6.8.** The check no longer rebuilds 24 status and type columns on every run.
- **Space moderators.** A moderator of a single space who opens the **Awaiting approval** link lands on that tab, not on an empty Flags tab.
- **Private space rules.** Adding an Everyone or Logged In rule to a private space asks with what the rule really allows, such as read only.
- **Your labels in every language.** If you rename Space, Topic, Reply or Member, translated sites can now word every sentence correctly. No text puts "this", "new", "my" or "all" right before your label, because gendered languages must match that word to a noun only you chose. A few short texts read differently in English, such as **Memberships** and **Started by me** in the header menu, and **Posted where you follow** for the notification about places you follow. Until your language's translation is updated, these new texts show in English.
- **Anonymous authors stay anonymous.** The moderation queue API no longer sends the username, profile link or id of an anonymous author to staff who may not reveal them.
- **Group forums keep the group's privacy.** A forum created together with a private or hidden BuddyPress group, but left public by mistake, gets the group's privacy after this update. If you made such a forum public on purpose, set it to public again in the space's settings. See [BuddyPress](../integrations/13-buddypress.md).
- **Group roles.** When a group admin or moderator gets a lower role, the role in the linked space follows. A space admin you appointed separately keeps the role.
- **Faster lists.** Topic lists, drafts, the spaces list and space search ask the database per page instead of per row.
- **Account deletion.** When a member confirms "Delete my account", the deletion runs in the background. A member with thousands of posts can be deleted, and the log says why if it cannot finish.
- **Deleted accounts.** Topics, replies and messages of a removed account say **Deleted account** everywhere. Settings > General > **Deleted accounts** can also delete their topics and replies; it is off by default. See [Privacy and GDPR](../admin-settings/20-privacy-and-gdpr.md).
- **Activity Log.** Find a member by username or email instead of a user number.
- **Invite links.** A link no longer says a member joined, or uses up one of its uses, when another plugin's rules kept them out.

## For developers

- **REST.** Post objects carry `url`, `tags` (`name`, `slug`) and `is_mature`; space objects carry `is_mature`. See [REST API](../developer-guide/01-rest-api.md).
- **Category covers.** Category objects carry `cover_image`; `POST /categories` and `PATCH /categories/{id}` accept it with the same rules as a space cover. The new `subcategory_layout` setting is `compact` or `cards`.
- **Compose block and shortcode.** The `types` attribute is gone: the space decides the post type.
- **Your own profile.** `GET /users/me` returns `first_name`, `last_name` and `nickname`; another member's profile never carries them.
- **Demo removal.** `DELETE /admin/demo-data` answers `409 jetonomy_demo_owner_content` until it gets `force=true`; `wp jetonomy demo-cleanup` asks, and `--yes` answers. The `jetonomy_demo_seed_extra` filter receives `poll_topics`.
- **New action.** `jetonomy_prime_topics` fires once before a page of topics is prepared for the API, so an extension can load what it adds in one query. See [Hooks Reference](../developer-guide/02-hooks-reference.md).
- **Account deletion.** Deleting an account over REST can answer `request-confirmed`: the member confirmed it and the deletion is running.

## What's new in Pro

- **Demo polls.** The sample topics that ask for a poll get one.
- **Reactions in the app.** The app shows only the reactions the site has switched on.
- **Auto-Rule holds say why.** A post held by an Auto-Rule shows which kind of rule held it, such as a filtered word or too many links.
- **Reply by email.** A reply with a photo in the text posts all of its text. The quoted message and the line above it stay out, also from HTML mail and when the answer is below the quote.
- **Custom fields.** Topic lists load all custom field values at once.
- **Upgrades on older databases.** On MariaDB and MySQL before 8.0.17, upgrades no longer rebuild 19 Pro columns every time.
