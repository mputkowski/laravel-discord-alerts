<?php

namespace mputkowski\DiscordAlerts\Console;

use Illuminate\Console\Command;
use mputkowski\DiscordAlerts\DiscordAlerts;

class TestCommand extends Command
{
    protected $signature = 'discord-alerts:test {message=Test message from laravel-discord-alerts}';

    protected $description = 'Send a test message to the default and exception report Discord channels';

    public function handle(DiscordAlerts $alerts): int
    {
        $reports = (string) $this->laravel['config']->get('discord-alerts.exception_reporting.channel');
        $exitCode = self::SUCCESS;

        foreach (array_unique(['default', $reports ?: 'default']) as $channel) {
            if ($alerts->send($this->argument('message'), ['title' => 'Discord alerts test', 'channel' => $channel])) {
                $this->info('Message sent to channel "' . $channel . '".');

                continue;
            }

            $this->error('Message to channel "' . $channel . '" was not delivered.');

            if ($alerts->lastError()) {
                $this->line($alerts->lastError());
            }

            $exitCode = self::FAILURE;
        }

        return $exitCode;
    }
}
