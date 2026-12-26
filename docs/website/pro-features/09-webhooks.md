# Webhooks

Automatically send community events to any external URL - connect Jetonomy to Zapier, n8n, your CRM, or any custom pipeline.

![Webhooks settings with one registered webhook and its events, above the Add Webhook form](../images/pro-webhooks.webp)

> **PRO** - This feature requires [Jetonomy Pro](https://wbcomdesigns.com/downloads/jetonomy-pro/).

## What You Will Learn

- How to create and manage webhook endpoints
- Which community events you can subscribe to
- How to test a webhook before going live
- How to read the delivery log to debug failures

## Why Webhooks Matter

Jetonomy lives inside WordPress - but your business does not. Your team lives in Slack. Your sales data lives in a CRM. Your analytics live in a data warehouse. Webhooks close that gap. Every time something happens in your community, Jetonomy can push that data wherever you need it - in real time, with zero polling.

## Enabling Webhooks

1. Go to **Jetonomy → Extensions** in your WordPress admin.
2. Find **Outbound Webhooks** and switch its toggle on.
3. A **Webhooks** item appears under the Jetonomy admin menu.

## Creating a Webhook

1. Go to **Jetonomy → Webhooks**.
2. Click **Add Webhook**.
3. Fill in the endpoint settings:

| Setting | Description |
|---------|-------------|
| **URL** | The HTTPS endpoint that will receive the POST request |
| **Events** | Which community events trigger this webhook |
| **Active** | Toggle the webhook on or off without deleting it |
| **Private spaces** | Off by default. Tick **Include private and hidden spaces** to also send topics, replies and member activity from members-only spaces. Leave it off for a public Slack channel or any service your members have not agreed to share with. Webhooks created before this option existed keep sending everything until you change them |

4. Click **Save Webhook**.

![Webhooks settings: the registered webhook with its events and status, and the Add Webhook form with Payload URL, Events and Active](../images/pro-webhooks-editor.webp)
## Available Events

Subscribe to any combination of these events:

| Event | Fires when... |
|-------|---------------|
| `post.created` | A new topic is published |
| `post.updated` | A topic is edited |
| `post.deleted` | A topic is deleted or trashed |
| `reply.created` | A new reply is posted |
| `reply.updated` | A reply is edited |
| `reply.deleted` | A reply is deleted or trashed |
| `user.registered` | A new user account is created |
| `user.trust_level_changed` | A member is promoted or demoted |
| `vote.cast` | A member votes on a topic or reply |
| `flag.created` | Content is flagged by a member |
| `flag.resolved` | A flag is resolved by a moderator |
| `space.member_joined` | A member joins a space |
| `space.member_left` | A member leaves a space |

You can create multiple webhooks pointing to different URLs with different event subsets - for example, one webhook for a Zapier workflow (post events only) and one for your CRM (member events only).

## Payload Format

Every webhook delivers a JSON body with this structure:

```json
{
  "event": "post.created",
  "timestamp": "2026-03-26T08:14:32Z",
  "text": "Topic created - How do I reset my password? - Priya Sharma - Support - https://yoursite.com/community/s/support/t/how-do-i-reset-my-password/",
  "data": {
    "id": 1024,
    "title": "How do I reset my password?",
    "author_id": 45,
    "space_id": 3,
    "created_at": "2026-03-26 08:14:32"
  }
}
```

`text` is the event as one readable line, with a link where there is one. `data` depends on the event.

The `data` object varies by event type. All events include `event`, `timestamp`, `text` and `data`.

## Verifying Payloads

Jetonomy creates a signing secret for every webhook when you add it; you do not type one. Open the webhook to copy its secret. Every request carries an `X-Jetonomy-Signature` header: `sha256=` followed by an HMAC-SHA256 signature of the raw request body, signed with that secret.

Verify on your server:

```php
$signature = hash_hmac( 'sha256', $raw_body, $your_secret );
$expected   = 'sha256=' . $signature;
$received   = $_SERVER['HTTP_X_JETONOMY_SIGNATURE'];

if ( ! hash_equals( $expected, $received ) ) {
    http_response_code( 401 );
    exit;
}
```

## Testing a Webhook

Before you point a webhook at a production system, send a test:

1. Open the webhook in **Jetonomy → Webhooks**.
2. Click **Send Test**.
3. Jetonomy sends a sample `test` event to your URL and shows the HTTP response code and body inline.

Use a tool like [webhook.site](https://webhook.site) to inspect the full request during development.

## Delivery Log

Every delivery attempt is logged. Go to **Jetonomy → Webhooks → [webhook name] → Delivery Log** to see:

- Timestamp of each attempt
- HTTP response code
- Response body (first 500 characters)
- Whether the delivery succeeded or failed

A failed delivery is not sent again. After five failures in a row the webhook is switched off; fix the address, then tick **Active** to switch it back on.

> **Tip:** If you see consistent failures, check that your endpoint returns a `2xx` response within 15 seconds. Jetonomy waits 15 seconds, then treats the delivery as failed. Developers can change the wait with the `jetonomy_pro_webhook_timeout` filter.

## Use Case Examples

- **Slack notifications** - Create an incoming webhook in Slack, paste its address as the **Payload URL** and choose your events. Each event arrives in the channel as one readable line.
- **CRM sync** - Push `user.registered` events to HubSpot or Salesforce to trigger a welcome sequence.
- **Zapier** - Connect any event to thousands of apps via a Zapier webhook trigger - no custom code needed.
- **Analytics pipeline** - Stream all events to a data warehouse like BigQuery or Amplitude for long-term retention and custom analysis.

## Upgrading From Older Versions

On Jetonomy 1.4.1 and newer every event in the list above fires reliably for real community activity. If you configured webhooks on an older version and saw zero deliveries despite real activity, update both the free and Pro plugins together to 1.4.1 or later - your existing webhooks start delivering without any reconfiguration.

## What's Next?

Send browser push notifications to members even when they are not on your site.

[Web Push Notifications →](10-web-push.md)
