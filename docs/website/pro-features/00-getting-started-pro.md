# Getting Started with Pro

Activate your license, switch on the extensions you need, and understand which capabilities gate each Pro feature. The license brings updates and the mobile app.

> **PRO** - This section covers [Jetonomy Pro](https://wbcomdesigns.com/downloads/jetonomy-pro/).

## What You Will Learn

- How to activate your Jetonomy Pro license
- How to enable and disable individual Pro extensions
- What your license tier does and does not change
- Which WordPress capabilities gate each Pro feature

## Activate Your License

Jetonomy Pro is a peer plugin to free Jetonomy. Install and activate free Jetonomy first, then install Jetonomy Pro - Pro shows an admin notice and stays dormant if the free plugin is not active.

1. Go to **Jetonomy → Settings → License** in your WordPress admin (License is a tab inside the free plugin's Settings page, not a standalone page).
2. Paste the license key from your purchase receipt.
3. Click **Activate**. Jetonomy validates the key against the store and shows the masked key and the expiry date.

Your license brings automatic updates and the mobile app. Every Pro feature on your site keeps working without one: if the license is missing, expired or not activated for this site, updates stop, the mobile app tells members it is not available, and the License tab, the Plugins screen and a short line on Jetonomy's own screens say why. A site with no license key yet counts as missing, so the Jetonomy Pro row on the Plugins screen shows "Updates are off: No license key has been added yet." with a Manage license link. This is intended: the row tells an administrator why updates are not arriving, while the features keep working. A valid license shows no notice and no renewal reminder, and no Pro notice appears outside Jetonomy's screens and that Plugins row. There is no per-extension tier.

> **Note:** Free and Pro always ship the same `x.y.z` version. Keep both updated together so the contracts between them stay in sync.

## Enable Extensions

Jetonomy Pro ships seventeen extensions. None of them do anything until you switch them on.

1. Go to **Jetonomy → Extensions** (the `jetonomy-extensions` page).
2. Each extension shows a card with its name, description, and a toggle.
3. Switch on the toggle for each extension you want. It works straight away; the toggle is the only switch.
4. Once an extension is on, its card shows where to set it up: a **Settings** link, its own page (for example **Manage badges**), **Turn on per space** for features you choose space by space, or a short note when there is nothing to set up. A message at the top of the page also names the next step right after you switch one on.

Developer note: the toggle stores the choice in the `jetonomy_pro_extensions` option (an array of extension IDs). Switching one on runs its one-time setup (for example, creating its database tables) and registers its hooks, REST routes and admin screens.

Disable an extension at any time from the same page. Disabling stops the feature and unregisters its hooks; it does not delete the data the extension already stored.

## License Tiers

| Tier | Who it suits |
|------|--------------|
| **Starter** | A single community getting started with Pro features |
| **Growth** | A growing community that needs the full extension set across more sites |
| **Agency** | Builders running Pro across many client sites |
| **Lifetime** | One-time purchase with ongoing updates |

All seventeen extensions are available on the paid tiers. Higher tiers raise the activation limits (number of sites) and support level rather than locking individual features behind a paywall. The exact site limits per tier are listed on your account page and on the [pricing page](https://jetonomy.org/pricing/).

## Capabilities

Pro registers five capabilities that gate its features. Each maps to the WordPress roles shown below by default; you can reassign them with any role-editor plugin if your community uses custom roles.

| Capability | Default roles | What it gates |
|------------|---------------|---------------|
| `jetonomy_manage_settings` | Administrator | Access to the Pro settings pages (License, Extensions, integration and extension settings tabs) |
| `jetonomy_manage_spaces` | Administrator | Per-space Pro admin controls - SEO Pro metadata, custom-field tabs, and creating site-wide announcements |
| `jetonomy_moderate` | Editor, Administrator | The actions Advanced Moderation rules can take on matched content |
| `jetonomy_vote` | Subscriber, Contributor, Author, Editor, Administrator | Casting Reactions and voting in Polls |
| `jetonomy_view_analytics` | Administrator | Viewing the community Analytics dashboard |

> **Note:** Most Pro REST write routes are additionally gated by `manage_options` for admin operations, and by trust level for member operations (for example, Private Messaging and Poll creation require Trust Level 1 or higher). See the per-feature pages and the [REST API reference](../developer-guide/01-rest-api.md) for the exact permission on each route.

## Data and Uninstall

Disabling an extension and deleting the plugin are two very different actions.

- **Disabling an extension** (from **Jetonomy → Extensions**) only unregisters that extension's hooks and stops its background work. Everything it already stored - its tables, options, and member content - stays in place, so re-enabling it later picks up exactly where you left off. Deactivating the whole Jetonomy Pro plugin leaves all Pro data untouched the same way.
- **Deleting the plugin** from the WordPress Plugins screen keeps your data by default. It removes Jetonomy Pro's database tables, Pro plugin options, Pro user meta (every `jetonomy_pro_` key), and Pro scheduled tasks only when **Jetonomy → Settings → General → Data → Remove all community data when Jetonomy is deleted** is ticked. Jetonomy Pro does not register its own WordPress capabilities - those belong to the free plugin and are cleaned up by its uninstall.

Only deleting with that setting on removes stored data - and it is irreversible - so back up your database first if there is any chance you will want the data again.

## What's Next?

Start with the engagement extensions members notice first.

[Emoji Reactions →](01-reactions.md)
