# Reply by Email

Let members reply to community discussions directly from their email client - no login required for that one reply.

> **PRO** - This feature requires [Jetonomy Pro](https://wbcomdesigns.com/downloads/jetonomy-pro/).

## What You Will Learn

- How Reply by Email works end to end
- How to choose and configure an inbound method (IMAP or webhook)
- How emails are parsed and turned into replies
- What limits and security checks apply

## Why Reply by Email Matters

Every step between "I got a notification" and "I posted a reply" loses members. Reply by Email removes all those steps. The member reads the notification in their inbox, types a reply directly, hits Send, and the reply appears in the community - without opening a browser or logging in. Removing that friction increases reply volume noticeably.

## How It Works

1. Jetonomy sends a notification email for a reply to a member's post or to a member's reply.
2. That email carries a unique Reply-To address like `reply+TOKEN@yourdomain.com`.
3. The member replies to that email.
4. The reply reaches Jetonomy, either because Jetonomy checks a mailbox (IMAP) or because your email provider forwards it to a webhook.
5. Jetonomy removes quoted text and creates a community reply attributed to that member.

Each Reply-To address is unique to the member and the topic. It encodes a signed token, so no login is required.

## Configuration

The Extensions toggle is the only switch. Reply by Email starts working as soon as it can read replies.

1. Go to **Jetonomy → Extensions**, find **Reply by Email**, and switch its toggle on.
2. Go to **Jetonomy → Settings → Reply by Email**. The box at the top says **Not set up yet** and names what is missing.
3. Fill in the fields below: for IMAP, the host, username and password; or choose the webhook method.
4. Click **Save Reply by Email Settings**. The box now says **Set up**.

Until it is set up, no reply address is added to notification emails, so members never reply into a mailbox nobody reads.

![The Jetonomy, Settings, Reply by Email screen](../images/pro-reply-by-email-settings.webp)

| Field | Description |
|-------|-------------|
| **Email Domain** | The domain used in Reply-To addresses, for example `reply.yoursite.com`. Defaults to your site's domain. Mail sent to this domain must be delivered to the mailbox or provider you set up below. |
| **Inbound Method** | **IMAP Polling (WP-Cron, every 5 minutes)** or **Inbound Webhook (Mailgun or SendGrid)**. |

### Method 1: IMAP Polling

Jetonomy logs in to a mailbox that receives mail for your Email Domain and checks its unread messages every 5 minutes. Your server's PHP needs the IMAP extension. Ask your host if you are not sure.

| Field | Description |
|-------|-------------|
| **IMAP Host** | Your mail server, for example `mail.yourdomain.com` |
| **IMAP Port** | The mail server port |
| **IMAP Username** | The mailbox login |
| **IMAP Password** | The mailbox password. Leave it blank when saving to keep the current password. |
| **IMAP Encryption** | **SSL/TLS (port 993)** or **STARTTLS (port 143)** |

### Method 2: Inbound Webhook

Your mail provider receives the mail for your Email Domain and forwards it to your site. Mailgun and SendGrid both work.

1. Choose **Inbound Webhook (Mailgun or SendGrid)** and save.
2. Copy the whole **Inbound Webhook URL**. It looks like `https://yoursite.com/wp-json/jetonomy/v1/reply-by-email/inbound?key=...`. The key at the end is created for you once and never changes when you save.
3. Point your provider at that URL:
   - **SendGrid:** Settings > Inbound Parse > Add Host & URL. Choose your Email Domain and paste the URL as the Destination URL. Leave "Send raw" unticked.
   - **Mailgun:** Receiving > Routes > Create Route. Match the recipients of your Email Domain, choose **Forward**, and paste the URL.
4. Optional, Mailgun only: copy the **HTTP webhook signing key** from Mailgun (Sending > Webhooks) into **Mailgun Signing Key** and save. Jetonomy then also checks the signature Mailgun puts on every delivery.

Jetonomy refuses any webhook request that has neither the key from the URL nor, when you saved a Mailgun signing key, a valid Mailgun signature. Mailgun signatures older than 15 minutes are refused too, so an old delivery cannot be replayed.

| Field | What to enter |
|---|---|
| **Inbound Webhook URL** | Shown, not edited. Paste the whole address, key included, into your provider. |
| **Mailgun Signing Key** | Optional. Mailgun's HTTP webhook signing key. Leave it blank when saving to keep the saved key, or tick **Remove the saved key** to clear it. Leave it empty for SendGrid, which does not sign inbound mail. |

## Email Parsing

Jetonomy parses the incoming email using these rules:

1. **Quoted lines removed** - Lines that begin with `>` (standard email quoting) are dropped, so the reply contains only the new text the member typed.
2. **Signature removed** - Everything after a standard `-- ` signature separator line is dropped.
3. **Plain text first** - Jetonomy reads the plain text part of the email. Blank lines become paragraph breaks. An email sent with only an HTML part is turned into plain text, and its quoted history is dropped.
4. **Attachments ignored** - Images and files in reply emails are not processed.

The reply goes through the same `wp_kses_post` sanitization as any other reply before it is saved. An email with no text left after cleanup is rejected.

## Limits and Security

- Each Reply-To address holds a signed token tied to one member and one topic. Jetonomy checks the signature before creating any reply, so a guessed address cannot post as another member.
- Tokens expire after 7 days. Notification emails older than 7 days cannot be replied to by email.
- Each member can post at most 10 replies by email per hour.
- The same email is posted only once. Mail providers resend when a site answers slowly, so Jetonomy remembers each email it has posted for 3 days and answers a repeat without posting it again.
- Reply-To addresses stay short and work in any letter case, so a mail server that lowercases addresses does not break them. Addresses in emails sent before this version keep working until they expire.
- The webhook route is public, so the key in its URL (and the Mailgun signature, when you saved a signing key) is its only access control. Keep the Inbound Webhook URL private.

## What's Next?

Rebrand the WordPress admin with your own name and icon.

[White Label →](12-white-label.md)
