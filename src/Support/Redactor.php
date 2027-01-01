<?php

namespace mputkowski\DiscordAlerts\Support;

use Illuminate\Support\Str;

/**
 * Best-effort scrub of credentials, by parameter name and in free text.
 */
class Redactor
{
    public const PLACEHOLDER = '[redacted]';

    /** Sensitive when found anywhere in a name, ignoring case and separators. */
    private const FRAGMENTS = [
        'password', 'passwd', 'passphrase', 'passcode', 'userpass', 'secret', 'token', 'credential', 'authorization',
        'cookie', 'session', 'signature', 'apikey', 'accesskey', 'privatekey', 'encryptionkey', 'signingkey',
        'cardnumber', 'ccnumber', 'creditcard', 'debitcard', 'securitycode', 'recoverycode', 'backupcode',
        'verificationcode', 'confirmationcode', 'twofactorcode', 'authcode', 'smscode', 'otpcode', 'pincode',
    ];

    /** Sensitive as a whole word of a name, trailing digits aside: "card_pin" and "PIN1", but not "shipping". */
    private const WORDS = ['pass', 'pwd', 'auth', 'jwt', 'pin', 'otp', 'totp', 'mfa', 'cvv', 'cvc', 'pan', 'ssn', 'iban'];

    /** Sensitive only as the entire name: "code" (OAuth, two-factor), but not "country_code". */
    private const NAMES = ['code', 'cardno', 'ccno'];

    /** Text is cut to this many bytes before scanning, which bounds the work on hostile input. */
    private const MAX_SCAN = 8000;

    private const PATTERNS = [
        // Credentials in URLs / DSNs.
        '#(://)[^/\s:]*:[^/\s]*@#' => '$1' . self::PLACEHOLDER . '@',
        // Must precede the name/value pairs, which would otherwise consume only the word "Bearer".
        '/\b(Bearer\s+)[A-Za-z0-9._~+\/=-]+/i' => '$1' . self::PLACEHOLDER,
        // JSON Web Tokens.
        '/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]*)?/' => self::PLACEHOLDER,
    ];

    // name=value, name: value, "name": "value", 'name' => 'value' and backslash-escaped JSON.
    // Matches up to the value, so that pairs nested in a harmless value are found as well.
    private const PAIR = <<<'REGEX'
        ~(?<![\p{L}\p{N}_.\[\]-])
        (?<name>[\p{L}\p{N}_.\[\]-]++)
        \\*+["']?\s*+(?<separator>=>|[=:])\s*+~xu
        REGEX;

    private const VALUE = <<<'REGEX'
        ~\G(?:
            \\++"[^"]*+"?
            | "(?:[^"\\]|\\.)*+"?
            | '(?:[^'\\]|\\.)*+'?
            | \[[^\]]*+\]?
            | \{[^}]*+\}?
        )?[^\s,;&)]*+~xsu
        REGEX;

    /** @var string[] */
    private readonly array $fragments;

    /**
     * @param string[] $names sensitive names in addition to the built-in ones
     */
    public function __construct(array $names = [])
    {
        // Names that normalize to '' are harmless: Str::contains() skips them.
        $this->fragments = array_merge(self::FRAGMENTS, array_map(fn ($name) => $this->normalize((string) $name), $names));
    }

    /**
     * Whether values under this name must not be shown. $parents are the names it is nested in.
     *
     * @param string[] $parents
     */
    public function sensitive(string $name, array $parents = []): bool
    {
        // card[number] and api[0][key] are the same as card_number and api_key.
        $path = $this->normalize(implode('', array_filter($parents, fn ($parent) => !ctype_digit($parent))) . $name);

        if (in_array($path, self::NAMES, true) || in_array($this->normalize($name), self::NAMES, true)) {
            return true;
        }

        if (Str::contains($path, $this->fragments)) {
            return true;
        }

        $words = preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $name) ?: [];
        $words = array_map(fn ($word) => strtolower(rtrim($word, '0..9')), $words);

        return array_intersect($words, self::WORDS) !== [];
    }

    /**
     * Redact credentials in free text. The result is valid UTF-8.
     */
    public function text(string $text): string
    {
        // Cut by bytes because it is cheap; mb_scrub() repairs a split character.
        $text = mb_scrub(substr($text, 0, self::MAX_SCAN));
        $text = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);

        if ($text === null || preg_match_all(self::PAIR, $text, $pairs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return self::PLACEHOLDER;
        }

        $result = '';
        $position = 0;

        foreach ($pairs as $pair) {
            $start = $pair[0][1] + strlen($pair[0][0]);

            // "code: 42" is an error code in prose; as a credential it comes in a URL.
            $prose = $pair['separator'][0] === ':' && strtolower($pair['name'][0]) === 'code';

            if ($start < $position || $prose || !$this->sensitive($pair['name'][0])) {
                continue;
            }

            if (!preg_match(self::VALUE, $text, $value, 0, $start)) {
                return self::PLACEHOLDER;
            }

            if ($value[0] === '') {
                continue;
            }

            $result .= substr($text, $position, $start - $position) . self::PLACEHOLDER;
            $position = $start + strlen($value[0]);
        }

        return $result . substr($text, $position);
    }

    private function normalize(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(mb_scrub($name)));
    }
}
