<?php

declare(strict_types=1);

namespace Diarsa\Logview\Services;

use Diarsa\Logview\Support\Masker;

/**
 * Turns the raw lines of one Monolog/Laravel entry into a structured array:
 *
 *   [2025-01-01 10:00:00] production.ERROR: Message {"userId":1,"exception":"[object] (Foo(code: 0): Msg at /app/x.php:10)
 *   [stacktrace]
 *   #0 /app/vendor/laravel/...(12): handle()
 *   #1 {main}
 *   "}
 */
final class LogParser
{
    public const LEVELS = ['EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR', 'WARNING', 'NOTICE', 'INFO', 'DEBUG'];

    public const HEADER = '/^\[(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}[^\]]*)\]\s+([\w.-]+?)\.([A-Za-z]+):\s?(.*)$/s';

    public const HEADER_MULTILINE = '/^\[\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}[^\]]*\]\s+[\w.-]+?\.[A-Za-z]+:/m';

    private const MAX_JSON_BYTES = 1048576;

    /**
     * @param list<string> $vendorPaths
     */
    public function __construct(
        private readonly Masker $masker,
        private readonly array $vendorPaths = ['/vendor/'],
        private readonly string $basePath = '',
    ) {
    }

    public static function isHeader(string $line): bool
    {
        return $line !== '' && $line[0] === '[' && preg_match(self::HEADER, $line) === 1;
    }

    /**
     * Fast header-only parse used for filtering before the full parse.
     *
     * @return array{timestamp: string, date: string, environment: string, level: string}|null
     */
    public static function header(string $line): ?array
    {
        if (! preg_match(self::HEADER, $line, $m)) {
            return null;
        }

        return [
            'timestamp' => $m[1],
            'date' => substr(str_replace('T', ' ', $m[1]), 0, 19),
            'environment' => $m[2],
            'level' => strtoupper($m[3]),
        ];
    }

    /**
     * @param list<string> $lines raw lines (masking is applied here)
     * @return array<string, mixed>
     */
    public function parse(array $lines, int $offset, bool $truncated = false): array
    {
        $raw = $this->masker->text(implode("\n", $lines));
        $lines = explode("\n", $raw);

        $entry = [
            'id' => $offset,
            'offset' => $offset,
            'timestamp' => null,
            'date' => null,
            'environment' => null,
            'level' => 'UNKNOWN',
            'message' => '',
            'message_json' => null,
            'context' => null,
            'exception' => null,
            'extra' => null,
            'stack_trace' => [],
            'app_frames' => 0,
            'vendor_frames' => 0,
            'raw' => $raw,
            'size' => strlen($raw),
            'truncated' => $truncated,
        ];

        $first = (string) array_shift($lines);

        if (! preg_match(self::HEADER, $first, $m)) {
            $entry['message'] = $first;
            $entry['extra'] = $lines === [] ? null : implode("\n", $lines);

            return $entry;
        }

        $entry['timestamp'] = $m[1];
        $entry['date'] = substr(str_replace('T', ' ', $m[1]), 0, 19);
        $entry['environment'] = $m[2];
        $entry['level'] = strtoupper($m[3]);

        [$message, $context, $exceptionHead] = $this->splitContext($m[4]);
        $entry['message'] = $message;
        $entry['context'] = $context === null ? null : $this->masker->array($context);

        // Remaining lines: exception continuation, [stacktrace], frames, closing "}
        $exceptionLines = $exceptionHead !== null ? [$exceptionHead] : [];
        $extra = [];
        $inTrace = false;

        foreach ($lines as $line) {
            $trimmed = trim($line);

            if ($trimmed === '[stacktrace]') {
                $inTrace = true;
                continue;
            }

            if (preg_match('/^#(\d+)\s+(.*)$/', $trimmed, $fm)) {
                $inTrace = true;
                $entry['stack_trace'][] = $this->frame((int) $fm[1], $fm[2]);
                continue;
            }

            if (preg_match('/^"\}\s*(\[\])?\s*$/', $trimmed)) {
                continue; // closing of the context JSON written by Laravel
            }

            if ($exceptionHead !== null && ! $inTrace) {
                $exceptionLines[] = $line;
            } else {
                $extra[] = $line;
            }
        }

        if ($exceptionLines !== []) {
            $entry['exception'] = $this->parseException(implode("\n", $exceptionLines));
        }

        $entry['extra'] = $extra === [] ? null : $this->unescape(implode("\n", $extra));

        foreach ($entry['stack_trace'] as $frame) {
            $frame['vendor'] ? $entry['vendor_frames']++ : $entry['app_frames']++;
        }

        $entry['message_json'] = $this->extractJson($entry['message']);

        return $entry;
    }

    /**
     * @return array{0: string, 1: array<mixed>|null, 2: string|null}
     */
    private function splitContext(string $rest): array
    {
        $rest = rtrim($rest);

        // Monolog prints empty context/extra as "[]"
        $rest = (string) preg_replace('/(\s+\[\]){1,2}$/', '', $rest);

        // Laravel exception context spanning several lines: {"...","exception":"[object] (Class(code: 0): ...
        $exPos = strpos($rest, '"exception":"[object] ');
        if ($exPos !== false) {
            $start = strrpos(substr($rest, 0, $exPos), ' {');
            if ($start !== false) {
                $message = substr($rest, 0, $start);
                $keys = rtrim(substr($rest, $start + 2, $exPos - $start - 2), ', ');
                $context = $keys !== '' ? json_decode('{' . $keys . '}', true) : null;
                $head = substr($rest, $exPos + strlen('"exception":"[object] '));
                $head = (string) preg_replace('/"\}\s*(\[\])?$/', '', $head);

                return [$message, is_array($context) ? $context : null, $head];
            }
        }

        // Single-line JSON context at the end: "Message {"key":"value"}"
        if ($rest !== '' && str_ends_with($rest, '}') && strlen($rest) <= self::MAX_JSON_BYTES) {
            $searchFrom = 0;
            for ($tries = 0; $tries < 25; $tries++) {
                $pos = strpos($rest, ' {', $searchFrom);
                if ($pos === false) {
                    break;
                }
                $decoded = json_decode(substr($rest, $pos + 1), true);
                if (is_array($decoded)) {
                    return [substr($rest, 0, $pos), $decoded, null];
                }
                $searchFrom = $pos + 1;
            }
        }

        return [$rest, null, null];
    }

    /**
     * @return array{class: string|null, code: string|null, message: string, file: string|null, line: int|null}
     */
    private function parseException(string $text): array
    {
        $text = $this->unescape($text);

        if (preg_match('/^\(?(.+?)\(code:\s*([^)]*)\):\s*(.*)\s+at\s+(.+?):(\d+)\)\s*$/s', $text, $m)) {
            return [
                'class' => $m[1],
                'code' => $m[2],
                'message' => $m[3],
                'file' => $this->shortPath($m[4]),
                'line' => (int) $m[5],
            ];
        }

        return ['class' => null, 'code' => null, 'message' => $text, 'file' => null, 'line' => null];
    }

    /**
     * @return array{index: int, file: string|null, line: int|null, call: string, vendor: bool}
     */
    private function frame(int $index, string $body): array
    {
        $body = $this->unescape($body);
        $file = null;
        $line = null;
        $call = $body;

        if (preg_match('/^(.+?)\((\d+)\):\s*(.*)$/', $body, $m)) {
            $file = $m[1];
            $line = (int) $m[2];
            $call = $m[3];
        }

        $vendor = $file === null; // {main}, [internal function]
        if ($file !== null) {
            foreach ($this->vendorPaths as $fragment) {
                if (str_contains($file, $fragment)) {
                    $vendor = true;
                    break;
                }
            }
        }

        return [
            'index' => $index,
            'file' => $file === null ? null : $this->shortPath($file),
            'line' => $line,
            'call' => $call,
            'vendor' => $vendor,
        ];
    }

    /** @return array<mixed>|null */
    private function extractJson(string $message): ?array
    {
        if (strlen($message) > self::MAX_JSON_BYTES) {
            return null;
        }

        foreach (['{', '['] as $char) {
            $pos = strpos($message, $char);
            if ($pos === false) {
                continue;
            }
            $decoded = json_decode(substr($message, $pos), true);
            if (is_array($decoded) && $decoded !== []) {
                return $this->masker->array($decoded);
            }
        }

        return null;
    }

    private function shortPath(string $file): string
    {
        if ($this->basePath !== '' && str_starts_with($file, $this->basePath . '/')) {
            return substr($file, strlen($this->basePath) + 1);
        }

        return $file;
    }

    /** Context strings are JSON-escaped by Monolog (App\\Foo, \"quoted\"). */
    private function unescape(string $text): string
    {
        if (! str_contains($text, '\\')) {
            return $text;
        }

        return str_replace(['\\\\', '\\"', '\\/'], ['\\', '"', '/'], $text);
    }
}
