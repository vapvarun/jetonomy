# Wbcom Stack Installer

The Add-ons tab shows the Wbcom plugins and themes that work with Jetonomy, which ones your site already has, and what each one adds. A free plugin installs in one click. Pro products open their product page, where you can buy them.

## What You Will Learn

- Where to find the companion installer
- Which companion plugins are available
- How the install and activate flow works

Go to **Jetonomy → Settings → Add-ons** to access the companion cards. The Add-ons tab is always available, and the companion cards appear on every install regardless of which other plugins are active.

## Available Companions

The tab groups the cards: **On this site**, **Add to your site** and **Recommended themes**. Each card shows a status badge and the action that matches it.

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

**Eventonomy**
Events, tickets and calendars. It runs alongside your community.

**Wbcom Assistant**
Sets up your site and fills it with sample people and content, then removes the samples in one click. The card links to its product page, where you can get it free.

## Recommended Themes

BuddyX is our free community theme. BuddyX Pro and Reign are premium. Each card says whether the theme is active on your site.

## How Install and Activate Works

Each companion card shows one of these states:

- **Connected** - the plugin is active and does something together with Jetonomy. The card says what.
- **Active** - the plugin is active and runs next to Jetonomy.
- **Installed, not active** - the plugin files are on disk but the plugin is not active. A single "Activate" button activates it without leaving the settings screen.
- **Not installed** - the plugin is not on disk. An "Install free" button triggers the one-click install.

When you click "Install free", Jetonomy posts to the store at `wbcomdesigns.com` using the companion's built-in free distribution key, retrieves the signed download URL, hands it to WordPress's own plugin installer, and then activates the plugin in one flow. You are redirected back to the Add-ons tab with a success or error notice. Free companions use a baked-in key and do not require you to enter any license. Pro companions are not listed here with an install button; their product page link opens the store so you can purchase and install manually.

Once a companion is active, Jetonomy's integration code detects it on every load and enables the matching features. Deactivating a companion from the standard Plugins screen returns those features to their unconnected state; no Jetonomy data is removed.

> **Developers:** the companion catalog itself is extendable with the `jetonomy_companions` filter, so a third-party plugin can add its own card to this screen. See [Admin Extensions - Wbcom Companion Catalog](../developer-guide/20-admin-extensions.md#wbcom-companion-catalog) for the filter signature and an example.

## What's Next?

See how member uploads are kept separate from your own media library.

[Community Media →](17-community-media.md)
