# Email Digest

Send a curated summary of community activity to members' inboxes - daily or weekly - so they never feel out of the loop.

![Email Digest settings with the default frequency, sender name and address, and subscription statistics](../images/pro-email-digest-settings.webp)

> **PRO** - This feature requires [Jetonomy Pro](https://wbcomdesigns.com/downloads/jetonomy-pro/).

![Email digest preview showing top posts from the week](../images/pro-email-digest.webp)
## What You Will Learn

- How to enable and configure the Email Digest
- What content appears in each digest
- How members control their digest frequency
- How to send a test digest as an admin

## Why Email Digest Matters

Most community members are not daily visitors. They join, participate a few times, and drift away - not because they lost interest, but because they forgot. A well-timed email digest brings them back. It shows them what they missed and gives them a reason to click.

## Enabling Email Digest

1. Go to **Jetonomy → Extensions** in your WordPress admin.
2. Find **Email Digest** and switch its toggle on.
3. Go to **Jetonomy → Settings → Email Digest** to choose the default frequency and, if you want, a sender name and address.

The Extensions toggle is the only switch. While it is on, digests go out; switch it off to stop them.

## Configuring the Digest

### Send Schedule

Daily digests go out once every 24 hours and weekly digests once every 7 days, counted from when Email Digest was first switched on. The **Next Digests** box on the Email Digest tab shows when the next of each will go.

The unsubscribe link in a digest works for the right member, and a plain-text digest is not replaced by a membership plugin's template (2.0.4).

### Digest Content

The digest compiles:

- **Top posts** - the most-upvoted new topics since the last digest
- **Active discussions** - posts with the most replies in the period
- **Spaces you follow** - activity in spaces the member has joined or bookmarked
- **Replies to your topics** - new replies on topics the member created or commented on
- 🏆 **Badges earned** *(new in 1.4.1)* - every badge the member earned during the digest window
- 🗳️ **Polls voted on** *(new in 1.4.1)* - every poll the member participated in during the window

> **How the new sections work:** badges and polls are tracked in a per-user buffer that's capped at 100 events with a 30-day TTL. The buffer is cleared only after a successful send, so opted-out members never accumulate state, and a missed send doesn't lose the activity.

## Member Notification Preferences

Each member controls their own digest frequency from **Profile → Notification Settings → Email**:

| Option | What it means |
|--------|---------------|
| **No digest** | No digest email. Single notification emails still go out as usual |
| **Daily digest** | One email per day summarizing activity |
| **Weekly digest** | One email per week summarizing activity |

Members who select **Daily** or **Weekly** stop receiving the single emails for replies to topics they follow and new topics in spaces they follow. The digest replaces those; it is not sent in addition to them. A member who has not chosen keeps those single emails.

The **Default frequency** in the Email Digest settings is **Weekly** out of the box. It is the choice a member sees pre-selected on their profile until they pick one; a member's own choice always wins. Changing it does not email anyone by itself.

## Admin Test Send

Before going live, send yourself a test digest to check formatting and content:

1. Go to **Jetonomy → Settings → Email Digest**.
2. In the **Actions** card, click **Preview Digest** to see it on screen, or **Send Test Daily** or **Send Test Weekly** to email it.

The test goes to your own account's email address and uses real community data for the chosen frequency. If your community is new and has little activity, the digest may look sparse - that is expected.

## Language

Since 2.1.0 each digest is written in the recipient's own language: the subject, headings, labels and dates all follow the language set on the member's profile. A test digest follows yours. If the member's language is not installed on the site, the digest goes out in the site language, and a test send says which language was used and that you can install the translation under **Settings > General**.

## Digest Statistics

The Email Digest settings page shows send statistics for the last 90 days:

| Stat | Description |
|------|-------------|
| **Digests sent** | Total number of emails delivered |
| **Preference breakdown** | How many members are on daily vs weekly vs none |

Open rates and click rates are available if you use a supported ESP adapter (SendGrid, Mailgun, SES, or Postmark) - basic `wp_mail` delivery does not provide tracking data.

## REST API

Email Digest exposes endpoints under `jetonomy/v1`:

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET` | `/users/me/digest-preferences` | Read the current member's digest frequency and section choices |
| `PATCH` | `/users/me/digest-preferences` | Update the current member's digest preferences |
| `POST` | `/admin/digest/test` | Send a test digest (admin) |
| `GET` | `/admin/digest/stats` | Read digest send statistics (admin) |

Members manage their own preferences; the `/admin/*` routes require `manage_options`. See the [REST API reference](../developer-guide/01-rest-api.md) for full payloads.

## What's Next?

Connect your community to external tools like Slack, CRMs, and Zapier using outbound webhooks.

[Outbound Webhooks →](09-webhooks.md)
