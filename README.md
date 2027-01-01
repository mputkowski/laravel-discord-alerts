# Laravel Discord Alerts

Send **exception reports** and **custom messages** from a Laravel application to a Discord text channel using an existing Discord bot. Each application posts to its own channel, configured entirely through environment variables.

- Rich embeds, colour-coded by level, with trace, request or console context
- Cache-based de-duplication of repeated exceptions
- Optional role, user, `@here` or `@everyone` mentions with tightly scoped `allowed_mentions`
- Safe by design: never throws into your application, never sends headers or cookies, and sends request parameters only if you opt in, with sensitive values redacted
- Silent no-op when unconfigured, so local and CI environments need no changes

## Requirements

| | Supported |
|---|---|
| PHP | 8.2 – 8.5 |
| Laravel | 11 – 13 |

> **Upgrading from 0.x:** PHP 8.2+ and Laravel 11+ are required since 1.0. Stay on `^0.1` for older versions, otherwise follow the 1.x notes below as well.

> **Upgrading from 1.x:** 2.0 changes the config file structure; the environment variables are unchanged. If you published the config, publish it again with `--force` and re-apply your changes; options at their old location are ignored, and without `channels.default` nothing is sent. `channel_id` is now `channels.default`, and `mention`, `ignore`, `trace_frames` and `dedupe` moved under `exception_reporting`.

## Installation

This package is not published to Packagist. Add the repository to the consuming application's `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/mputkowski/laravel-discord-alerts.git" }
    ],
    "require": {
        "mputkowski/laravel-discord-alerts": "^2.0"
    }
}
```

```bash
composer update mputkowski/laravel-discord-alerts
```

Composer resolves versions from git tags.

The service provider and the `DiscordAlerts` facade alias are registered through package auto-discovery. To customise the configuration, publish it:

```bash
php artisan vendor:publish --tag=discord-alerts-config
```

## Discord setup

1. Use your existing bot and copy its token.
2. Create one text channel per application and grant the bot **View Channel**, **Send Messages** and **Embed Links** on it (permission integer `19456`, or `150528` with **Mention Everyone**).
3. Enable **Developer Mode** in Discord, right-click the channel and choose **Copy Channel ID**.
4. To ping a role, the role must be mentionable, or the bot needs the **Mention Everyone** permission (`131072`).

## Configuration

```dotenv
DISCORD_ALERTS_BOT_TOKEN=
DISCORD_ALERTS_CHANNEL_ID=
DISCORD_ALERTS_MENTION=        # optional, exception reports only
DISCORD_ALERTS_INCLUDE_REQUEST_DATA=false # optional, include request parameters in exception reports
```

If the token or the channel ID is empty, nothing is sent.

`DISCORD_ALERTS_MENTION` accepts `role:123`, `user:123`, `everyone` or `here`. A bare ID is treated as a role.

| Option | Default | Description |
|---|---|---|
| `bot_token` | `env('DISCORD_ALERTS_BOT_TOKEN')` | Discord bot token |
| `channels.default` | `env('DISCORD_ALERTS_CHANNEL_ID')` | Channel used when none is given |
| `channels.*` | none | Further named channels, e.g. `'billing' => env('DISCORD_ALERTS_CHANNEL_BILLING')` |
| `timeout` | `3` | Connect and request timeout in seconds |
| `date_format` | `H:i d.m.Y` | PHP date format of the embed footer, in the app timezone |

Options under `exception_reporting` (any you leave out of a published config keep their defaults):

| Option | Default | Description |
|---|---|---|
| `channel` | `default` | Channel name from `channels`, or a raw channel ID |
| `mention` | `env('DISCORD_ALERTS_MENTION')` | Ping added to the report |
| `ignore` | `[]` | Extra exception classes that are never reported |
| `include_request_data.enabled` | `env('DISCORD_ALERTS_INCLUDE_REQUEST_DATA', false)` | Include query and body parameters |
| `include_request_data.redact` | `[]` | Extra parameter names to redact, e.g. `['email', 'phone']`. Also applied to `name=value` pairs in exception messages |
| `trace_frames` | `5` | Trace frames included in the embed |
| `dedupe.enabled` | `true` | Suppress identical exceptions |
| `dedupe.ttl` | `300` | Seconds an identical exception (class, file, line, message with numbers and quoted values ignored) is suppressed |
| `dedupe.store` | `null` | Cache store, `null` for the default |

## Usage

### Reporting exceptions

In `bootstrap/app.php`:

```php
use mputkowski\DiscordAlerts\Facades\DiscordAlerts;

->withExceptions(function (Exceptions $exceptions) {
    $exceptions->report(function (Throwable $e) {
        DiscordAlerts::report($e);
    });
})
```

The following are skipped automatically: exceptions your handler does not report (`$dontReport`), those listed in `exception_reporting.ignore`, authentication, authorization, validation, model-not-found and token-mismatch exceptions, and HTTP exceptions with a 4xx status (other 5xx HTTP exceptions are reported, but 503, which is what maintenance mode throws, is skipped).

Each report contains the exception class, message, location, a trimmed stack trace and context: for HTTP requests the method, URL without query string, user ID and IP; for console commands the command name (arguments and options are omitted); for queue jobs the job class and queue.

#### Request data

To see which parameters caused an exception, set `DISCORD_ALERTS_INCLUDE_REQUEST_DATA=true`, or decide per call (this overrides the config either way):

```php
DiscordAlerts::report($e, ['request' => true]);
```

The report then gets **Query** and **Body** fields (form or JSON input, nested names joined with dots):

```
order.qty: -1
order.note: "leave at the door"
password: [redacted]
invoice: [file, 48213 bytes]
```

- Values of sensitive names (passwords, tokens, secrets, API keys, sessions, card numbers, PINs, one-time codes and similar) are replaced with `[redacted]`, including inside nested arrays and JSON strings. Add your own with `include_request_data.redact`; a name matches anywhere, ignoring case and separators, so `phone` also covers `customerPhone`.
- Credentials inside other values (URL logins, `token=…`, bearer tokens, JWTs) are redacted on a best-effort basis.
- Values are escaped and shown in a code block, so input cannot inject markdown, links or mentions. Long input is truncated, and file names and contents are never sent.
- **Everything else is posted as is**, including personal data such as names, emails and addresses. List those in `include_request_data.redact` if they must not reach Discord.
- With de-duplication on, only the first occurrence in each `dedupe.ttl` window is reported, so you see that request's parameters.

### Custom messages

```php
DiscordAlerts::send('Deploy finished');

DiscordAlerts::send('Payment failed', [
    'channel' => 'billing',        // named channel or raw channel ID
    'level'   => 'error',          // info (default) | warning | error
    'title'   => 'Stripe webhook',
    'fields'  => [
        'Order'  => '#1234',
        'Amount' => '49.00 EUR',
    ],
    'mention' => 'role:123456',    // send() only pings when asked
]);
```

| Level | Colour | Title prefix |
|---|---|---|
| `info` | blue | none |
| `warning` | orange | 🟠 |
| `error` | red | 🚨 |

Message text, titles and fields are markdown-escaped. Both `report()` and `send()` return a boolean indicating whether Discord accepted the message and never throw.

### Test command

```bash
php artisan discord-alerts:test
```

Sends a test message to the default channel, and to `exception_reporting.channel` if that is a different one, and reports whether each was delivered. The exit code is non-zero if any of them failed.

## Behaviour and limits

- Delivery is synchronous with a short timeout. Failed calls (including rate limits) are dropped, not retried.
- If the cache store is unavailable, de-duplication is skipped so the alert is still sent.
- Content is truncated to Discord's limits (4096-character description, 25 fields, 6000 characters per embed) without breaking code blocks.

## Testing

```bash
composer install
vendor/bin/phpunit
```

CI runs the suite against PHP 8.2 – 8.5 and Laravel 11 – 13.
