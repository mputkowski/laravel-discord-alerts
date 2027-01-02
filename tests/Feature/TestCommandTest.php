<?php

namespace mputkowski\DiscordAlerts\Tests\Feature;

use GuzzleHttp\Psr7\Response;
use mputkowski\DiscordAlerts\Tests\TestCase;

class TestCommandTest extends TestCase
{
    public function test_sends_once_when_exceptions_use_the_default_channel(): void
    {
        $this->fakeDiscord();

        $this->artisan('discord-alerts:test')->expectsOutput('Message sent to channel "default".')->assertExitCode(0)->run();

        $this->assertSame(['/api/v10/channels/111/messages'], $this->paths());
    }

    public function test_sends_to_the_exception_channel_as_well(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.channel', 'billing');
        $this->fakeDiscord();

        $this->artisan('discord-alerts:test')->expectsOutput('Message sent to channel "billing".')->assertExitCode(0)->run();

        $this->assertSame(['/api/v10/channels/111/messages', '/api/v10/channels/222/messages'], $this->paths());
    }

    public function test_fails_when_the_exception_channel_is_unknown(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.channel', 'biling');
        $this->fakeDiscord([new Response(200), new Response(404, [], '{"message": "Unknown Channel", "code": 10003}')]);

        $this->artisan('discord-alerts:test')
            ->expectsOutput('Message sent to channel "default".')
            ->expectsOutput('Message to channel "biling" was not delivered.')
            ->expectsOutputToContain('Unknown Channel')
            ->assertExitCode(1)
            ->run();
    }

    public function test_fails_when_the_exception_channel_has_no_id(): void
    {
        $this->app['config']->set('discord-alerts.channels.billing', null);
        $this->app['config']->set('discord-alerts.exception_reporting.channel', 'billing');
        $this->fakeDiscord();

        $this->artisan('discord-alerts:test')
            ->expectsOutput('Message to channel "billing" was not delivered.')
            ->expectsOutput('Channel "billing" has no ID configured.')
            ->assertExitCode(1)
            ->run();
    }

    public function test_exception_channel_is_tested_even_if_the_default_fails(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.channel', 'billing');
        $this->fakeDiscord([new Response(403), new Response(200)]);

        $this->artisan('discord-alerts:test')
            ->expectsOutput('Message to channel "default" was not delivered.')
            ->expectsOutput('Message sent to channel "billing".')
            ->assertExitCode(1)
            ->run();
    }

    private function paths(): array
    {
        return array_map(fn (array $entry) => $entry['request']->getUri()->getPath(), $this->history);
    }
}
