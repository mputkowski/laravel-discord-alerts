<?php

namespace mputkowski\DiscordAlerts\Formatting;

use mputkowski\DiscordAlerts\Support\Redactor;
use Throwable;

class ExceptionFormatter
{
    public const MESSAGE_LIMIT = 1000;

    private readonly string $basePath;
    private readonly int $frames;

    public function __construct(string $basePath, int $frames = 5, private readonly Redactor $redactor = new Redactor())
    {
        $this->basePath = rtrim($basePath, '/\\');
        $this->frames = max(0, $frames);
    }

    /**
     * @param string[] $contextLines pre-formatted markdown lines (request / console context)
     * @param array $fields embed fields (request data)
     */
    public function format(Throwable $e, string $footer, array $contextLines = [], array $fields = []): array
    {
        $class = explode("\0", $e::class)[0];
        $short = class_basename($class);

        $lines = [];
        if (str_contains($class, '\\')) {
            $lines[] = '**Class:** `' . $class . '`';
        }

        $message = trim($e->getMessage());
        $lines[] = '**Message:** ' . ($message === '' ? '(none)' : $this->escape(Truncator::limit($this->redact($message), self::MESSAGE_LIMIT)));
        $lines[] = '**Location:** `' . $this->relative($e->getFile()) . ':' . $e->getLine() . '`';

        $description = implode("\n", array_merge($lines, $contextLines));

        $trace = $this->trace($e);
        if ($trace !== '') {
            $description .= "\n\n" . '```php' . "\n" . $trace . "\n" . '```';
        }

        return Truncator::embed([
            'title' => '🚨 ' . $short,
            'description' => $description,
            'color' => MessageFormatter::LEVELS['error']['color'],
            'fields' => $fields,
            'footer' => ['text' => $footer],
        ], keepFields: true);
    }

    /**
     * Best-effort scrub of values that commonly end up in exception messages.
     */
    private function redact(string $message): string
    {
        // Illuminate QueryException appends the SQL with bound values.
        $message = preg_replace('/\s*\((?:Connection: [^,)]*, )?SQL: .*$/s', ' (SQL redacted)', $message) ?? Redactor::PLACEHOLDER;

        return $this->redactor->text($message);
    }

    /**
     * Messages can quote user input, so unlike send() they must not render [text](url) links.
     */
    private function escape(string $message): string
    {
        return str_replace(['[', ']'], ['\\[', '\\]'], Truncator::escape($message));
    }

    private function trace(Throwable $e): string
    {
        $frames = $e->getTrace();
        $out = [];

        foreach (array_slice($frames, 0, $this->frames) as $i => $frame) {
            $call = (isset($frame['class']) ? $frame['class'] . $frame['type'] : '') . $frame['function'] . '()';
            $where = isset($frame['file']) ? $this->relative($frame['file']) . ':' . ($frame['line'] ?? '?') : '[internal function]';
            $out[] = str_replace('```', "'''", '#' . $i . ' ' . $where . ' ' . $call);
        }

        if (count($frames) > $this->frames) {
            $out[] = '… ' . (count($frames) - $this->frames) . ' more frames';
        }

        return implode("\n", $out);
    }

    private function relative(string $path): string
    {
        if ($this->basePath !== '' && str_starts_with($path, $this->basePath . DIRECTORY_SEPARATOR)) {
            return substr($path, strlen($this->basePath) + 1);
        }

        return $path;
    }
}
