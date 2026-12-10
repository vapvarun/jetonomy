# AI: One Seam to the WordPress AI Client

Every Jetonomy Pro AI feature (spam and moderation review, summaries, reply suggestions, the draft-a-reply button) calls one method: `Jetonomy_Pro\Extensions\Ai\AI_Client::chat()`. That method is the only place a prompt leaves the plugin.

## Which path runs

1. **WordPress AI Client (WordPress 7.0+).** When `wp_supports_ai()` is true and a connector in **Settings > Connectors** can generate text, the prompt goes through `wp_ai_client_prompt()`. Provider, key and model are the connector's; Jetonomy has no AI key field for this path.
2. **Legacy provider keys.** Below WordPress 7.0, or with no connector, the adapters saved on the Jetonomy AI tab (OpenAI, Anthropic, Ollama, custom) run unchanged. Saved keys are never deleted.
3. **None.** The AI tab, the REST error and the CLI say so plainly: "Needs WordPress 7.0 and an AI provider in Settings > Connectors."

If the core call fails, the failure is logged under the provider `wp-ai-client` and the legacy chain gets its turn.

## Reading the state

```php
$status = $client->status();
// ['path' => 'core'|'legacy'|'none', 'label', 'reason', 'message', 'core_usable', 'adapters']
```

- REST: `GET /jetonomy/v1/ai/status` (administrators). No keys are returned.
- CLI: `wp jetonomy-pro ai list-providers` includes `active_path`.
- Settings: a notice at the top of **Jetonomy > Settings > AI**.

`reason` is `ok`, `unsupported_wp`, `ai_disabled` (the `wp_supports_ai` filter or `WP_AI_SUPPORT`) or `no_connector`.

## Controlling it

Use core's own switches; Jetonomy adds none:

```php
// Core reports AI unavailable: Jetonomy skips the core path (saved legacy keys, if any, still run).
add_filter( 'wp_supports_ai', '__return_false' );
```

The daily budget, per-feature toggles and the member hourly limit apply on both paths.

## Flags from the AI reviewer

The batch reviewer files its "flag" outcome through `Jetonomy\Moderation\Moderation_Service::auto_flag( $type, $id, $description )`, the same call every content rule uses, so the row shape, the `jetonomy_flag_created` action and notifications are identical. `$description` is optional; empty keeps the generic rule sentence.
