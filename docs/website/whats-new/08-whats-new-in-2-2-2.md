---
title: "What's New in 2.2.2"
category: "whats-new"
order: 8
---

# What's New in 2.2.2

A demo community any site can show, category covers with a Cards layout, mature spaces, tags and sharing for the mobile app, and fixes to demo removal, the moderation queue, post types and the database check.

> **Note:** Jetonomy 2.2.2 and Jetonomy Pro 2.2.2 are released together. Jetonomy Pro 2.2.2 needs Jetonomy 2.2.2 or later, so update both at the same time.

## For your members

- **Tags and sharing in the app.** Topics in the mobile app show their tags, and a Share button sends the topic's link.
- **Follow from the app.** Members can follow a topic or a whole category from the app, the same as on the website.
- **Display name in the app.** Edit Profile in the app shows first name, last name and nickname, so a member who picks another display name can switch back to an earlier one.
- **Phone bottom bar.** The **+** stays visible while you are writing a new topic.
- **Search finds exact titles.** A title with words like "about" or "what", or a question mark at the end, is found when you search it.
- **Same-title topics.** Two topics with one title posted at the same moment each get their own address.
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

## For developers

- **REST.** Post objects carry `url`, `tags` (`name`, `slug`) and `is_mature`; space objects carry `is_mature`. See [REST API](../developer-guide/01-rest-api.md).
- **Category covers.** Category objects carry `cover_image`; `POST /categories` and `PATCH /categories/{id}` accept it with the same rules as a space cover. The new `subcategory_layout` setting is `compact` or `cards`.
- **Compose block and shortcode.** The `types` attribute is gone: the space decides the post type.
- **Your own profile.** `GET /users/me` returns `first_name`, `last_name` and `nickname`; another member's profile never carries them.
- **Demo removal.** `DELETE /admin/demo-data` answers `409 jetonomy_demo_owner_content` until it gets `force=true`; `wp jetonomy demo-cleanup` asks, and `--yes` answers. The `jetonomy_demo_seed_extra` filter receives `poll_topics`.

## What's new in Pro

- **Demo polls.** The sample topics that ask for a poll get one.
- **Reactions in the app.** The app shows only the reactions the site has switched on.
- **Auto-Rule holds say why.** A post held by an Auto-Rule shows which kind of rule held it, such as a filtered word or too many links.
- **Upgrades on older databases.** On MariaDB and MySQL before 8.0.17, upgrades no longer rebuild 19 Pro columns every time.
