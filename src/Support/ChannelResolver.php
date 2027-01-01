<?php

namespace mputkowski\DiscordAlerts\Support;

class ChannelResolver
{
    private const DEFAULT = 'default';

    public function __construct(private readonly array $channels)
    {
    }

    /**
     * Resolve an alias, a raw channel ID, or the default channel. Returns '' when
     * the default channel is not configured.
     */
    public function resolve(mixed $channel = null): string
    {
        $channel = (string) $channel;

        if ($channel === '') {
            $channel = self::DEFAULT;
        }

        if (array_key_exists($channel, $this->channels)) {
            return (string) $this->channels[$channel];
        }

        return $channel === self::DEFAULT ? '' : $channel;
    }
}
