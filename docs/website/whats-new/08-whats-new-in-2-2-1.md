---
title: "What's New in 2.2.1"
category: "whats-new"
order: 8
---

# What's New in 2.2.1

Mature spaces, tags and sharing for the mobile app, and fixes to the moderation queue, post types and the database check.

> **Note:** Jetonomy and Jetonomy Pro are released together. Jetonomy Pro 2.2.1 requires Jetonomy 2.2.1, so update both at the same time.

## For your members

- **Tags and sharing in the app.** Topics in the mobile app show their tags, and a Share button sends the topic's link.
- **Follow from the app.** Members can follow a topic or a whole category from the app, the same as on the website.

## For site owners

- **Mature spaces.** In a space's settings, tick **Mature content**. The website shows the space as usual; the mobile app hides it, and its topics, until a member turns on mature content in the app's settings. See [Space Settings](../spaces-and-categories/04-space-settings.md).
- **Avatars.** Members without a profile picture show their initials again, not the Gravatar placeholder.
- **Appointed moderators.** A moderator appointed on a space's Members tab keeps the role even when an access rule let them in.
- **Moderation queue.** A reported reply waiting for approval shows how many open reports it has.
- **Post types.** A topic always takes its space's post type, whichever way it was created, so the API can no longer store a blank or wrong type.
- **Database check.** On MariaDB and MySQL before 8.0.17, the check no longer rebuilds two invite-link columns on every run.

## For developers

- **REST.** Post objects carry `url`, `tags` (`name`, `slug`) and `is_mature`; space objects carry `is_mature`. See [REST API](../developer-guide/01-rest-api.md).
- **Compose block and shortcode.** The `types` attribute is gone: the space decides the post type.

## What's new in Pro

- **Reactions in the app.** The app shows only the reactions the site has switched on.
- **Upgrades on older databases.** On MariaDB and MySQL before 8.0.17, upgrades no longer rebuild 19 Pro columns every time.
