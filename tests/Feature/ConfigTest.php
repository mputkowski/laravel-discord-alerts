<?php

namespace mputkowski\DiscordAlerts\Tests\Feature;

use mputkowski\DiscordAlerts\DiscordAlertsServiceProvider;
use mputkowski\DiscordAlerts\Tests\TestCase;

class ConfigTest extends TestCase
{
    public function test_partial_exception_reporting_keeps_the_package_defaults(): void
    {
        $this->app['config']->set('discord-alerts', ['exception_reporting' => [
            'channel' => 'billing',
            'ignore' => [\DomainException::class],
            'dedupe' => ['ttl' => 60],
        ]]);

        (new DiscordAlertsServiceProvider($this->app))->register();

        $this->assertSame([
            'channel' => 'billing',
            'mention' => null,
            'ignore' => [\DomainException::class],
            'include_request_data' => ['enabled' => false, 'redact' => []],
            'trace_frames' => 5,
            'dedupe' => ['enabled' => true, 'ttl' => 60, 'store' => null],
        ], $this->app['config']->get('discord-alerts.exception_reporting'));
    }
}
