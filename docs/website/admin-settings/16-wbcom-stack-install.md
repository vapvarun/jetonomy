# Wbcom Stack Installer

The Wbcom stack section of the Integrations tab lets you install companion plugins from the Wbcom family without leaving WordPress. Each companion adds a distinct capability alongside your Jetonomy community. Installing is one click for free companions; Pro companions require your own valid license from the store.

## What You Will Learn

- Where to find the companion installer
- Which companion plugins are available
- How the install and activate flow works

Go to **Jetonomy → Settings → Integrations** to access the companion cards. The Integrations tab is always available, and the companion cards appear on every install regardless of which other plugins are active.

## Available Companions

Jetonomy ships with a built-in catalog of six companions. Each card shows a status badge (Connected, Installed, or Not installed) and the action that matches that status.

**WB Gamification**
Points, badges, and leaderboards for posts, replies, and community activity. Adds gamified recognition directly into your community alongside trust levels.

**MediaVerse**
A social media layer with photo and video feeds that runs next to your community discussions. It is a separate feed, not part of Jetonomy topics: to let members attach files and images inside topics and replies, use the File Attachments extension in Jetonomy Pro.

**BuddyNext**
Community engine that adds profiles, activity feeds, and member spaces. Pairs with Jetonomy to give members a social home next to their discussion spaces.

**Learnomy**
Sell and deliver online courses. With Jetonomy Pro installed, community spaces can be gated on course enrollment so enrolled students get in automatically; the free plugin alone does not gate spaces by course.

**WP Career Board**
Job listings and applicant management with employer profiles. It runs alongside your community; Jetonomy does not turn job posts into topics.

**Listora**
Member-submitted directory listings. It runs alongside your community; listings are not shared into discussions.

## How Install and Activate Works

Each companion card shows one of three states:

- **Connected** - the companion is installed and active. Jetonomy detects it automatically via a capability probe. Where the pair does something together, a "what this unlocks" line appears on the card. No action is needed.
- **Installed, activate** - the plugin files are on disk but the plugin is not active. A single "Activate" button activates it without leaving the settings screen.
- **Not installed** - the plugin is not on disk. An "Install free" button triggers the one-click install.

When you click "Install free", Jetonomy posts to the store at `wbcomdesigns.com` using the companion's built-in free distribution key, retrieves the signed download URL, hands it to WordPress's own plugin installer, and then activates the plugin in one flow. You are redirected back to the Integrations tab with a success or error notice. Free companions use a baked-in key and do not require you to enter any license. Pro companions are not listed here with an install button; their product page link opens the store so you can purchase and install manually.

Once a companion is active, Jetonomy's integration code detects it on every load and enables the matching features. Deactivating a companion from the standard Plugins screen returns those features to their unconnected state; no Jetonomy data is removed.

> **Developers:** the companion catalog itself is extendable with the `jetonomy_companions` filter, so a third-party plugin can add its own card to this screen. See [Admin Extensions - Wbcom Companion Catalog](../developer-guide/20-admin-extensions.md#wbcom-companion-catalog) for the filter signature and an example.

## What's Next?

See how member uploads are kept separate from your own media library.

[Community Media →](17-community-media.md)
