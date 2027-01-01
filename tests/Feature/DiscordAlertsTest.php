<?php

namespace mputkowski\DiscordAlerts\Tests\Feature;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Validation\ValidationException;
use mputkowski\DiscordAlerts\Facades\DiscordAlerts;
use mputkowski\DiscordAlerts\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DiscordAlertsTest extends TestCase
{
    public function test_send_posts_embed_with_bot_auth_to_default_channel(): void
    {
        $this->fakeDiscord();

        $this->assertTrue(DiscordAlerts::send('Deploy finished'));

        $request = $this->history[0]['request'];
        $this->assertSame('https://discord.com/api/v10/channels/111/messages', (string) $request->getUri());
        $this->assertSame('Bot secret-token', $request->getHeaderLine('Authorization'));

        $payload = $this->payload();
        $this->assertSame('Deploy finished', $payload['embeds'][0]['description']);
        $this->assertSame(['parse' => []], $payload['allowed_mentions']);
        $this->assertArrayNotHasKey('content', $payload);
        $this->assertSame(1, preg_match('/^\d{2}:\d{2} \d{2}\.\d{2}\.\d{4}$/', $payload['embeds'][0]['footer']['text']));
    }

    public function test_send_options(): void
    {
        $this->fakeDiscord();

        DiscordAlerts::send('Payment failed', [
            'channel' => 'billing',
            'level' => 'error',
            'title' => 'Stripe webhook',
            'fields' => ['Order' => '#1234', 'Amount' => '49.00 EUR'],
            'mention' => 'role:123456',
        ]);

        $this->assertStringContainsString('/channels/222/messages', (string) $this->history[0]['request']->getUri());

        $payload = $this->payload();
        $this->assertSame('<@&123456>', $payload['content']);
        $this->assertSame('🚨 Stripe webhook', $payload['embeds'][0]['title']);
        $this->assertCount(2, $payload['embeds'][0]['fields']);
        $this->assertTrue($payload['embeds'][0]['fields'][0]['inline']);
    }

    public function test_noop_when_unconfigured(): void
    {
        $this->app['config']->set('discord-alerts.bot_token', '');
        $this->fakeDiscord();

        $this->assertFalse(DiscordAlerts::send('x'));
        $this->assertFalse(DiscordAlerts::report(new \Exception('x')));
        $this->assertCount(0, $this->history);
    }

    public function test_noop_when_channel_empty(): void
    {
        $this->app['config']->set('discord-alerts.channels.default', '');
        $this->fakeDiscord();

        $this->assertFalse(DiscordAlerts::send('x'));
        $this->assertCount(0, $this->history);
    }

    public function test_never_throws_on_http_errors_or_timeouts(): void
    {
        $this->fakeDiscord([
            new Response(429),
            new Response(500),
            new Response(403),
            new ConnectException('timeout', new Request('POST', 'x')),
        ]);

        $this->assertFalse(DiscordAlerts::send('a'));
        $this->assertFalse(DiscordAlerts::send('b'));
        $this->assertFalse(DiscordAlerts::send('c'));
        $this->assertFalse(DiscordAlerts::send('d'));
    }

    public function test_last_error_explains_the_failure(): void
    {
        $this->fakeDiscord([
            new Response(403, [], '{"message": "Missing Access", "code": 50001}'),
            new ConnectException('timeout', new Request('POST', 'x')),
            new Response(200),
        ]);

        $this->assertFalse(DiscordAlerts::send('a'));
        $this->assertStringContainsString('HTTP 403: Missing Access (code 50001)', DiscordAlerts::lastError());

        $this->assertFalse(DiscordAlerts::send('b'));
        $this->assertStringContainsString('timeout', DiscordAlerts::lastError());

        $this->assertTrue(DiscordAlerts::send('c'));
        $this->assertNull(DiscordAlerts::lastError());
    }

    public function test_last_error_explains_missing_configuration(): void
    {
        $this->app['config']->set('discord-alerts.bot_token', '');
        $this->fakeDiscord();

        $this->assertFalse(DiscordAlerts::send('a'));
        $this->assertStringContainsString('DISCORD_ALERTS_BOT_TOKEN', DiscordAlerts::lastError());
    }

    public function test_report_sends_exception_embed_with_configured_mention(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.mention', 'role:999');
        $this->fakeDiscord();

        $this->assertTrue(DiscordAlerts::report(new \RuntimeException('Boom')));

        $payload = $this->payload();
        $this->assertSame('<@&999>', $payload['content']);
        $this->assertSame('🚨 RuntimeException', $payload['embeds'][0]['title']);
        $this->assertStringContainsString('**Message:** Boom', $payload['embeds'][0]['description']);
    }

    public function test_report_posts_to_the_default_channel(): void
    {
        $this->fakeDiscord();

        $this->assertTrue(DiscordAlerts::report(new \RuntimeException('x')));

        $this->assertStringContainsString('/channels/111/messages', (string) $this->history[0]['request']->getUri());
    }

    public function test_report_posts_to_the_configured_channel(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.channel', 'billing');
        $this->fakeDiscord();

        $this->assertTrue(DiscordAlerts::report(new \RuntimeException('x')));
        $this->assertTrue(DiscordAlerts::send('x'));

        $this->assertStringContainsString('/channels/222/messages', (string) $this->history[0]['request']->getUri());
        $this->assertStringContainsString('/channels/111/messages', (string) $this->history[1]['request']->getUri());
    }

    public function test_noop_when_default_channel_is_not_defined(): void
    {
        $this->app['config']->set('discord-alerts.channels', ['billing' => '222']);
        $this->fakeDiscord();

        $this->assertFalse(DiscordAlerts::send('x'));
        $this->assertFalse(DiscordAlerts::report(new \RuntimeException('x')));
        $this->assertCount(0, $this->history);
    }

    public function test_trace_frames_limits_the_reported_trace(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.trace_frames', 1);
        $this->fakeDiscord();

        DiscordAlerts::report(new \RuntimeException('x'));

        $description = $this->payload()['embeds'][0]['description'];
        $this->assertStringContainsString('#0 ', $description);
        $this->assertStringNotContainsString('#1 ', $description);
    }

    public function test_ignored_exceptions_are_skipped(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.ignore', [\DomainException::class]);
        $this->fakeDiscord();

        $this->assertFalse(DiscordAlerts::report(new NotFoundHttpException()));
        $this->assertFalse(DiscordAlerts::report(ValidationException::withMessages(['a' => 'b'])));
        $this->assertFalse(DiscordAlerts::report(new \DomainException('ignored by config')));
        $this->assertCount(0, $this->history);
    }

    public function test_dedupe_suppresses_second_identical_report(): void
    {
        $this->fakeDiscord();

        $make = function () {
            return new \RuntimeException('same');
        };

        $first = $make();
        $this->assertTrue(DiscordAlerts::report($first));
        $this->assertFalse(DiscordAlerts::report($first));
        $this->assertCount(1, $this->history);
    }

    public function test_failed_delivery_does_not_suppress_the_next_report(): void
    {
        $this->fakeDiscord([new Response(500), new Response(200)]);

        $e = new \RuntimeException('same');
        $this->assertFalse(DiscordAlerts::report($e));
        $this->assertTrue(DiscordAlerts::report($e));
    }

    public function test_5xx_http_exceptions_are_reported_except_maintenance_503(): void
    {
        $this->fakeDiscord();

        $this->assertTrue(DiscordAlerts::report(new \Symfony\Component\HttpKernel\Exception\HttpException(500, 'boom')));
        $this->assertFalse(DiscordAlerts::report(new \Symfony\Component\HttpKernel\Exception\HttpException(503, 'maintenance')));
    }

    public function test_dedupe_ignores_dynamic_values_in_message(): void
    {
        $this->fakeDiscord();

        $make = function ($id) {
            return new \RuntimeException("No record 'abc$id' with id $id");
        };

        $this->assertTrue(DiscordAlerts::report($make(1)));
        $this->assertFalse(DiscordAlerts::report($make(2)));
    }

    public function test_send_with_unexpected_option_types_does_not_throw(): void
    {
        $this->fakeDiscord();

        $this->assertFalse(DiscordAlerts::send('hi', ['title' => new \stdClass()]));
    }

    public function test_zero_field_values_are_kept(): void
    {
        $this->fakeDiscord();

        DiscordAlerts::send('Queue', ['fields' => ['Failed jobs' => 0]]);

        $this->assertSame('0', $this->payload()['embeds'][0]['fields'][0]['value']);
    }

    public function test_dedupe_can_be_disabled(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.dedupe.enabled', false);
        $this->fakeDiscord();

        $e = new \RuntimeException('same');
        $this->assertTrue(DiscordAlerts::report($e));
        $this->assertTrue(DiscordAlerts::report($e));
        $this->assertCount(2, $this->history);
    }

    public function test_report_never_includes_secrets_from_the_request(): void
    {
        $this->fakeDiscord();
        $this->app->instance('request', \Illuminate\Http\Request::create('https://app.test/orders/5?token=abc', 'POST', ['password' => 'hunter2']));

        DiscordAlerts::report(new \RuntimeException('x'));

        $body = json_encode($this->payload());
        $this->assertStringNotContainsString('hunter2', $body);
        $this->assertStringNotContainsString('token=abc', $body);
    }

    public function test_request_data_is_included_when_enabled_in_config(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.include_request_data', ['enabled' => true, 'redact' => ['pesel']]);
        $this->fakeDiscord();
        $this->bindRequest();

        $this->assertTrue(DiscordAlerts::report(new \RuntimeException('x')));

        $this->assertSame([
            ['name' => 'Query', 'value' => "```\npage: \"2\"\n```", 'inline' => false],
            ['name' => 'Body', 'value' => "```\nqty: \"-1\"\npassword: [redacted]\npesel: [redacted]\n```", 'inline' => false],
        ], $this->payload()['embeds'][0]['fields']);
    }

    public function test_configured_names_are_redacted_in_the_exception_message(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.include_request_data.redact', ['email']);
        $this->fakeDiscord();

        DiscordAlerts::report(new \RuntimeException('Invalid row email=bob@x.pl id=5'));

        $description = $this->payload()['embeds'][0]['description'];
        $this->assertStringNotContainsString('bob', $description);
        $this->assertStringContainsString('id=5', $description);
    }

    public function test_request_option_overrides_config(): void
    {
        $this->fakeDiscord();
        $this->bindRequest();

        DiscordAlerts::report(new \RuntimeException('off by default'));
        DiscordAlerts::report(new \RuntimeException('on per call'), ['request' => true]);

        $this->assertArrayNotHasKey('fields', $this->payload(0)['embeds'][0]);
        $this->assertCount(2, $this->payload(1)['embeds'][0]['fields']);
    }

    public function test_request_option_can_disable_config(): void
    {
        $this->app['config']->set('discord-alerts.exception_reporting.include_request_data.enabled', true);
        $this->fakeDiscord();
        $this->bindRequest();

        DiscordAlerts::report(new \RuntimeException('x'), ['request' => false]);

        $this->assertArrayNotHasKey('fields', $this->payload()['embeds'][0]);
    }

    public function test_unreadable_request_does_not_prevent_the_report(): void
    {
        $this->fakeDiscord();
        $this->app->bind('request', function () {
            throw new \LogicException('no request');
        });

        // Console context never touches the request, so only the request data can fail here.
        $this->assertTrue(DiscordAlerts::report(new \RuntimeException('x'), ['request' => true]));
    }

    private function bindRequest(): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create(
            'https://app.test/orders?page=2',
            'POST',
            ['qty' => '-1', 'password' => 'hunter2', 'pesel' => '90010112345']
        ));
    }
}
