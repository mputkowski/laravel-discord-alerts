<?php

namespace mputkowski\DiscordAlerts\Support;

use Illuminate\Http\Request;
use mputkowski\DiscordAlerts\Formatting\Truncator;
use SplFileInfo;
use Throwable;

/**
 * Turns request input into embed fields that are safe to post: values of sensitive
 * names are redacted, everything else is escaped, size-limited and fenced.
 * Headers and cookies are never read.
 */
class RequestData
{
    private const MAX_DEPTH = 5;
    private const MAX_LINES = 50;
    private const MAX_NAME = 50;
    private const MAX_VALUE = 200;
    /** Longer names, in bytes, are treated as sensitive without matching, which bounds the work on hostile input. */
    private const MAX_RAW_NAME = 1000;
    private const MAX_JSON = 65536;

    public function __construct(private readonly Redactor $redactor = new Redactor())
    {
    }

    /**
     * @return array<int, array{name: string, value: string, inline: bool}>
     */
    public function fields(Request $request): array
    {
        // For GET and HEAD Laravel exposes the query as the request body.
        $body = match (true) {
            $request->isJson() => $request->json()->all(),
            in_array($request->getRealMethod(), ['GET', 'HEAD'], true) => [],
            default => $request->request->all(),
        };

        $fields = [];
        foreach (['Query' => $request->query->all(), 'Body' => array_replace_recursive($body, $request->allFiles())] as $name => $data) {
            if ($data) {
                $fields[] = ['name' => $name, 'value' => $this->render($data), 'inline' => false];
            }
        }

        return $fields;
    }

    private function render(array $data): string
    {
        $lines = [];
        $this->flatten($data, [], '', $lines);

        if (count($lines) > self::MAX_LINES) {
            $lines[self::MAX_LINES] = Truncator::MARKER;
        }

        return Truncator::limit("```\n" . implode("\n", $lines) . "\n```", Truncator::FIELD_VALUE);
    }

    /**
     * Collect "path: value" lines, stopping just past the limits so render() can tell it was cut.
     *
     * @param string[] $parents raw names $data is nested in
     * @param string $prefix the same names, escaped for display
     */
    private function flatten(array $data, array $parents, string $prefix, array &$lines): void
    {
        // [{"name": "password", "value": "..."}], as sent by serializeArray() and settings forms.
        $label = $data['name'] ?? $data['key'] ?? null;
        $sensitiveValue = is_string($label)
            && (strlen($label) > self::MAX_RAW_NAME || $this->redactor->sensitive($label));

        foreach ($data as $name => $value) {
            if (count($lines) > self::MAX_LINES || mb_strlen(implode("\n", $lines)) > Truncator::FIELD_VALUE) {
                return;
            }

            $name = (string) $name;

            // PHP parses a JSON body without a JSON content type as one parameter named after the whole body.
            if (preg_match('/^[\s_]*[\[{]/', $name)) {
                $lines[] = $prefix . '[JSON sent as form data, ' . strlen($name) . ' bytes]';
                continue;
            }

            if (strlen($name) > self::MAX_RAW_NAME) {
                $lines[] = $prefix . '[long name, ' . strlen($name) . ' bytes]: ' . Redactor::PLACEHOLDER;
                continue;
            }

            $path = $prefix . $this->escape($name, self::MAX_NAME);

            if (($sensitiveValue && $name === 'value') || $this->redactor->sensitive($name, $parents)) {
                $lines[] = $path . ': ' . Redactor::PLACEHOLDER;
                continue;
            }

            $value = is_string($value) ? $this->decode($value) : $value;

            if (is_array($value) && $value && count($parents) + 1 < self::MAX_DEPTH) {
                $this->flatten($value, [...$parents, $name], $path . '.', $lines);
            } else {
                $lines[] = $path . ': ' . $this->value($value);
            }
        }
    }

    /**
     * Unwrap JSON inside a string (webhooks, Livewire) so that it gets the same name-based redaction.
     */
    private function decode(string $value): string|array
    {
        $decoded = $value;

        // Twice, for JSON that was encoded twice.
        for ($i = 0; $i < 2 && is_string($decoded) && strlen($decoded) <= self::MAX_JSON; $i++) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : $value;
    }

    private function value(mixed $value): string
    {
        return match (true) {
            is_string($value) => '"' . $this->escape($value, self::MAX_VALUE) . '"',
            $value === [] => '[]',
            is_array($value) => '[array]',
            $value instanceof SplFileInfo => $this->file($value),
            is_object($value) => '[object]',
            default => (string) json_encode($value),
        };
    }

    private function file(SplFileInfo $file): string
    {
        try {
            return '[file, ' . $file->getSize() . ' bytes]';
        } catch (Throwable $e) {
            return '[file]'; // already moved, or the upload failed
        }
    }

    /**
     * Redact, then escape as in a JSON string so that control characters cannot forge lines.
     */
    private function escape(string $text, int $max): string
    {
        $json = (string) json_encode($this->redactor->text($text), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Make invisible characters (zero-width, bidi overrides, C1 controls, DEL) visible.
        $json = (string) preg_replace_callback(
            '/[\p{Cf}\x{7F}-\x{9F}]/u',
            fn (array $m) => sprintf('\u{%X}', mb_ord($m[0])),
            substr($json, 1, -1)
        );

        // Limited after escaping, which can make text several times longer.
        if (mb_strlen($json) > $max) {
            $json = mb_substr($json, 0, $max) . '…';
        }

        // A backtick could close the surrounding code block.
        return str_replace('`', "'", $json);
    }
}
