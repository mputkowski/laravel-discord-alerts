<?php

return [
    'bot_token' => env('DISCORD_ALERTS_BOT_TOKEN'),

    // Named channels usable as send(..., ['channel' => 'billing'])
    'channels' => [
        'default' => env('DISCORD_ALERTS_CHANNEL_ID'), // used when no channel is given
        // 'billing' => env('DISCORD_ALERTS_CHANNEL_BILLING'),
    ],

    'exception_reporting' => [
        'channel' => 'default', // name from the list above or a raw channel ID

        // Accepts role:123, user:123, everyone, here (a bare ID is treated as a role).
        'mention' => env('DISCORD_ALERTS_MENTION'),

        // Exceptions that are never reported, in addition to the built-in defaults
        // (authentication, authorization, validation, model not found, 4xx HTTP errors,
        // token mismatch) and the application's exception handler rules.
        'ignore' => [
            // App\Exceptions\SomethingHarmless::class,
        ],

        // Query and body parameters. Off by default: values of sensitive names (password,
        // token, card number, ...) are redacted, but any other personal data in the request
        // is posted to Discord. Override per call: report($e, ['request' => true]).
        'include_request_data' => [
            'enabled' => env('DISCORD_ALERTS_INCLUDE_REQUEST_DATA', false),

            // Extra names to redact, matched anywhere in a name ignoring case and separators.
            // Also applied to name=value pairs in exception messages, even when request data is off.
            'redact' => [
                // 'email', 'phone',
            ],
        ],

        'trace_frames' => 5, // frames included in the embed

        'dedupe' => [
            'enabled' => true,
            'ttl' => 300, // seconds; same exception (class + file + line + message) is sent once per ttl
            'store' => null, // null = default cache store
        ],
    ],

    'timeout' => 3, // seconds, connect + request
    'date_format' => 'H:i d.m.Y', // PHP date() format of the embed footer, app timezone
];
