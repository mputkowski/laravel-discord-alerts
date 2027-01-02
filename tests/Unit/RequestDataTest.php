<?php

namespace mputkowski\DiscordAlerts\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use mputkowski\DiscordAlerts\Support\Redactor;
use mputkowski\DiscordAlerts\Support\RequestData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RequestDataTest extends TestCase
{
    public function test_query_and_body_are_separate_fields_with_types_preserved(): void
    {
        $fields = (new RequestData())->fields($this->json(
            ['id' => 5, 'code_name' => '5', 'active' => false, 'note' => null, 'tags' => [], 'user' => ['name' => 'Zoë']],
            '/orders?page=2'
        ));

        $this->assertSame([
            ['name' => 'Query', 'value' => "```\npage: \"2\"\n```", 'inline' => false],
            ['name' => 'Body', 'value' => "```\nid: 5\ncode_name: \"5\"\nactive: false\nnote: null\ntags: []\nuser.name: \"Zoë\"\n```", 'inline' => false],
        ], $fields);
    }

    public function test_get_query_is_not_repeated_as_body(): void
    {
        // Laravel exposes the query as the input source of GET requests.
        $request = Request::createFromBase(Request::create('/orders?page=2'));

        $this->assertSame(['Query'], array_column((new RequestData())->fields($request), 'name'));
    }

    public function test_request_without_input_has_no_fields(): void
    {
        $this->assertSame([], (new RequestData())->fields(Request::create('/orders')));
    }

    #[DataProvider('sensitiveNames')]
    public function test_sensitive_names_are_redacted(string $name): void
    {
        $body = $this->body([$name => 'hunter2', 'id' => 5]);

        $this->assertStringNotContainsString('hunter2', $body);
        $this->assertStringContainsString($name . ': [redacted]', $body);
        $this->assertStringContainsString('id: 5', $body);
    }

    public static function sensitiveNames(): array
    {
        $names = [
            'password', 'password_confirmation', 'newPassword', 'user_pass', '_token', 'accessToken', 'API-KEY',
            'client_secret', 'Authorization', 'auth', 'cardNumber', 'card_pin', 'cvv', 'otp', 'code',
            'recovery_code', 'session_id', 'iban', 'signature', 'verification_code', 'two_factor_code', 'sms_code',
            'backup_code', 'pincode', 'PINCode', 'OTPCode', 'pin1', 'pass1', 'userpass', 'credit_card', 'cardNo',
            'encryption_key',
        ];

        return array_combine($names, array_map(fn ($name) => [$name], $names));
    }

    public function test_similar_harmless_names_are_kept(): void
    {
        $body = $this->body(['author' => 'a', 'shipping' => 'b', 'country_code' => 'c', 'company' => 'd', 'card_notes' => 'e']);

        $this->assertSame("```\nauthor: \"a\"\nshipping: \"b\"\ncountry_code: \"c\"\ncompany: \"d\"\ncard_notes: \"e\"\n```", $body);
    }

    public function test_everything_below_a_sensitive_name_is_redacted(): void
    {
        $body = $this->body(['credentials' => ['login' => 'bob', 'list' => ['hunter2']]]);

        $this->assertSame("```\ncredentials: [redacted]\n```", $body);
    }

    public function test_configured_names_extend_the_built_in_ones(): void
    {
        $body = $this->body([
            'customerTaxId' => 'hunter2', 'Hasło' => 'hunter3', 'password' => 'hunter4', 'id' => 5,
        ], ['tax-id', 'hasło', '']);

        $this->assertStringNotContainsString('hunter', $body);
        $this->assertStringContainsString('id: 5', $body);
    }

    #[DataProvider('secretValues')]
    public function test_secrets_inside_values_are_redacted(string $value): void
    {
        $body = $this->body(['note' => $value]);

        $this->assertStringNotContainsString('hunter2', $body);
        $this->assertStringContainsString('[redacted]', $body);
    }

    public static function secretValues(): array
    {
        return [
            'double-encoded json' => [json_encode('{"password":"hunter2"}')],
            'json in malformed json' => ['{"payload":"{\\"password\\":\\"my hunter2\\"}"'],
            'oauth code in url' => ['https://a.test/cb?code=hunter2'],
            'signature in url' => ['https://a.test/cb?x=1&signature=hunter2'],
            'url password without user' => ['redis://:hunter2@host'],
            'url password with at sign' => ['mysql://root:p@hunter2@db'],
            'malformed json list' => ['{"password":["a","hunter2"]'],
            'escaped quote' => ['password="ab\\"cd hunter2"'],
            'php array' => ["['password' => 'hunter2']"],
            'json string' => ['{"id":1,"password":"hunter2"}'],
            'malformed json' => ['{"id":1,"password":"my hunter2"'],
            'url parameter' => ['https://a.test/reset?reset_token=hunter2&x=1'],
            'url credentials' => ['mysql://root:hunter2@db/app'],
            'bearer' => ['Bearer hunter2'],
            'jwt' => ['x eyJhbGciOiJIUzI1NiJ9.eyJodW50ZXIyIjoxfQ.hunter2'],
        ];
    }

    public function test_names_split_across_nesting_are_redacted(): void
    {
        $body = $this->body([
            'card' => ['number' => '4111', 'brand' => 'visa'],
            'api' => [['key' => 'hunter2']],
            'customer' => ['phone' => '555'],
        ], ['customer_phone']);

        $this->assertSame(
            "```\ncard.number: [redacted]\ncard.brand: \"visa\"\napi.0.key: [redacted]\ncustomer.phone: [redacted]\n```",
            $body
        );
    }

    public function test_value_of_a_sensitive_name_value_pair_is_redacted(): void
    {
        $body = $this->body([['name' => 'password', 'value' => 'hunter2'], ['name' => 'qty', 'value' => '5']]);

        $this->assertSame("```\n0.name: \"password\"\n0.value: [redacted]\n1.name: \"qty\"\n1.value: \"5\"\n```", $body);
    }

    public function test_configured_names_apply_inside_values(): void
    {
        $body = $this->body(['next' => 'https://a.test/?email=bob&page=2'], ['email']);

        $this->assertSame("```\nnext: \"https://a.test/?email=[redacted]&page=2\"\n```", $body);
    }

    public function test_value_next_to_an_oversized_label_is_redacted(): void
    {
        $body = $this->body(['value' => 'hunter2', 'name' => str_repeat('a', 1001)]);

        $this->assertStringContainsString('value: [redacted]', $body);
        $this->assertStringNotContainsString('hunter2', $body);
    }

    public function test_json_sent_as_form_data_is_not_shown_as_a_name(): void
    {
        $request = Request::create('/x', 'POST', ['{"card_number":"4111","email":"bob"}' => '', 'id' => '5']);

        $this->assertSame(
            "```\n[JSON sent as form data, 36 bytes]\nid: \"5\"\n```",
            (new RequestData())->fields($request)[0]['value']
        );
    }

    public function test_heavily_escaped_value_does_not_hide_later_parameters(): void
    {
        $body = $this->body(['bin' => str_repeat("\x01", 200), 'zero_width' => str_repeat("\u{200B}", 200), 'qty' => -1]);

        $this->assertStringContainsString('bin: "\u0001', $body);
        $this->assertStringContainsString('qty: -1', $body);
    }

    public function test_overlong_name_is_not_shown(): void
    {
        $body = $this->body([str_repeat('a', 1001) => ['b' => 'c'], 'id' => 5]);

        $this->assertSame("```\n[long name, 1001 bytes]: [redacted]\nid: 5\n```", $body);
    }

    public function test_input_cannot_break_out_of_the_code_block(): void
    {
        $body = $this->body(["k```\n@everyone" => "```\n[click](https://evil.test) \u{202E}\x1b[31m"]);

        $this->assertSame(2, substr_count($body, '`') / 3);
        $this->assertStringStartsWith("```\n", $body);
        $this->assertStringEndsWith("\n```", $body);
        $this->assertCount(3, explode("\n", $body));
        $this->assertStringNotContainsString("\u{202E}", $body);
        $this->assertStringNotContainsString("\x1b", $body);
    }

    public function test_invalid_utf8_still_produces_encodable_output(): void
    {
        $request = Request::create('/x', 'POST', ["na\xffme" => "va\xfflue", 'id' => '5']);
        $body = (new RequestData())->fields($request)[0]['value'];

        $this->assertStringContainsString('na?me: "va?lue"', $body);
        $this->assertStringContainsString('id: "5"', $body);
    }

    public function test_large_input_stays_within_the_field_limit(): void
    {
        $body = $this->body(['long' => str_repeat('token', 200000), 'items' => array_fill(0, 5000, str_repeat('ż', 300))]);

        $this->assertLessThanOrEqual(1024, mb_strlen($body));
        $this->assertStringContainsString('… truncated', $body);
        $this->assertStringEndsWith("\n```", $body);
    }

    public function test_deep_nesting_is_cut(): void
    {
        $data = 'deepest';
        for ($i = 0; $i < 20; $i++) {
            $data = ['a' => $data];
        }

        $this->assertSame("```\na.a.a.a.a: [array]\n```", $this->body($data));
    }

    public function test_uploaded_files_show_only_their_size(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'rd');
        file_put_contents($path, 'hunter2');

        try {
            $file = new UploadedFile($path, 'private-name.txt', 'text/plain', null, true);
            $body = (new RequestData())->fields(Request::create('/x', 'POST', ['id' => '5'], [], ['doc' => $file]))[0]['value'];
        } finally {
            unlink($path);
        }

        $this->assertSame("```\nid: \"5\"\ndoc: [file, 7 bytes]\n```", $body);
    }

    private function body(array $data, array $redact = []): string
    {
        return (new RequestData(new Redactor($redact)))->fields($this->json($data))[0]['value'] ?? '';
    }

    private function json(array $data, string $uri = '/x'): Request
    {
        return Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data));
    }
}
