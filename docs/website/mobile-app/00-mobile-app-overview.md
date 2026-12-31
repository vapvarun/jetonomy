---
title: "Mobile App Overview"
category: "mobile-app"
order: 0
---

# Mobile App Overview

Jetonomy communities have a native **iOS and Android app**. Your members get a real mobile app for your forum - feed, topics, replies, votes, spaces, notifications, messaging, reactions, polls, and badges - and it automatically shows **your** logo, color, and community name.

A native iOS and Android app for Jetonomy is in testing. It is not in the App Store or Google Play yet.

> **The app is part of Jetonomy Pro.** It works on a site running Jetonomy Pro with a valid licence. On a site running only Jetonomy Free, or when the Pro licence is missing or expired, the app tells members it is not available for this community, and they keep using the website. The app stays on for 7 days after the licence's expiry date, so a renewal has time to reach your site. After you renew, it comes back within about an hour.

> **Requires Jetonomy 1.6.0 or newer** for the per-site branding endpoint (`/app/config`). Older sites still work with default styling.

![The Jetonomy mobile app home feed, themed with a community's own accent color, showing topics sorted by Hot, New, or Top](../images/mobile-app/01-home.webp)

## What you will learn

- What the mobile app is and how it connects to your site
- What it takes to ship your own branded app
- Where to set your branding and how members sign in

## How it works

The app connects **directly to your WordPress site** over the Jetonomy REST API (`jetonomy/v1`). There is no middleman server and no separate account system - members sign in with your site, and your data stays on your site.

```
Member's phone  ->  Jetonomy App  ->  Your WordPress site (jetonomy/v1 REST API)
```

When the app opens your community it reads your branding from `GET /wp-json/jetonomy/v1/app/config` (logo, accent color, community name) and themes itself to match.

## Two ways to ship it

| Option | Best for | What members see |
|---|---|---|
| **Shared Jetonomy app** | Trying it out, smaller communities, members who belong to several communities | A generic app they point at your site; it themes itself with your branding |
| **Your own branded app** | Established communities that want their own store presence | Your icon and name in the App Store / Play Store, published under your own developer accounts |

Both use the same codebase. You set the in-app branding (logo, color, name) the same way in either case - see [Brand Your App](01-brand-your-app.md).

## What members can do

![The Spaces screen in the mobile app, listing forums and Q&A spaces with category filters, member counts, and recent activity](../images/mobile-app/02-spaces.webp)

- Browse the feed across spaces (Hot / New / Top), post topics and questions, reply, and vote
- Join forums, Q&A, and idea spaces; get notifications; search
- Follow a topic, a space or a whole category; see a topic's tags and share its link
- Spaces you mark as mature stay hidden until a member turns on mature content in the app's settings
- Private messaging, reactions, polls, custom badges, custom fields, and native push, when you switch those Pro features on
- Belong to several communities and switch between them in one app
- Read offline - the last-seen content is available without a connection

## Next steps

- [Brand Your App](01-brand-your-app.md) - set your logo, color, and community name
- [Connect Members](02-connect-members.md) - how admins and members sign in
- [Get the App](03-get-the-app.md) - how to get a branded app of your own
