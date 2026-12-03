<?php

declare(strict_types=1);

namespace Diarsa\Logview\Services;

use Generator;
use RuntimeException;

/**
 * Memory-safe backward reader for (very) large log files.
 *
 * - Never loads the whole file: it fseek()s backwards in fixed chunks
 *   (default 64 KB) so memory stays O(chunk_size + max_entry_bytes)
 *   regardless of file size (100 MB, 1 GB, 10 GB ...).
 * - The pagination cursor is a plain byte offset: the start of the oldest
 *   entry returned. The next page reads everything *before* that offset.
 *   Offsets stay valid while the file grows (appends happen after them).
 * - Multi-line entries (stack traces, SQL, pretty JSON) are assembled by
 *   accumulating lines bottom-up until a header line "[YYYY-MM-DD ...]" is
 *   found, which closes the entry.
 */
final class LogStreamReader
{
    public function __construct(
        private readonly int $chunkSize = 65536,
        private readonly int $maxEntryBytes = 524288,
    ) {
    }

    /**
     * Yields `byteOffset => line` from bottom to top, starting before $before.
     *
     * @return Generator<int, string>
     */
    public function linesBackward(string $path, ?int $before = null): Generator
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException("Unable to open log file [{$path}].");
        }

        try {
            $size = (int) (fstat($fh)['size'] ?? 0);
            $pos = $before === null ? $size : max(0, min($before, $size));
            $carry = ''; // head-less fragment of a line that starts at $pos (or earlier)

            while ($pos > 0) {
                $read = min($this->chunkSize, $pos);
                $pos -= $read;
                fseek($fh, $pos);
                $data = (string) fread($fh, $read) . $carry;

                $lines = explode("\n", $data);
                $carry = (string) array_shift($lines); // may be incomplete: wait for the previous chunk

                $offset = $pos + strlen($data);
                for ($i = count($lines) - 1; $i >= 0; $i--) {
                    $offset -= strlen($lines[$i]);
                    yield $offset => rtrim($lines[$i], "\r");
                    $offset--; // the "\n"
                }
                unset($lines, $data);

                // A single pathological line (e.g. a 200 MB JSON dump): don't buffer it.
                // Locate its real start by scanning back for "\n" and keep only its head.
                if ($pos > 0 && strlen($carry) > $this->maxEntryBytes) {
                    $start = $this->findLineStart($fh, $pos);
                    fseek($fh, $start);
                    $head = (string) fread($fh, $this->maxEntryBytes);
                    yield $start => rtrim($head, "\r") . ' …[line truncated]';
                    $carry = '';
                    $pos = $start > 0 ? $start - 1 : 0; // skip the "\n" preceding the line
                }
            }

            if ($carry !== '') {
                if (strlen($carry) > $this->maxEntryBytes) {
                    $carry = substr($carry, 0, $this->maxEntryBytes) . ' …[line truncated]';
                }
                yield 0 => rtrim($carry, "\r");
            }
        } finally {
            fclose($fh);
        }
    }

    /**
     * Yields `startOffset => ['lines' => list<string>, 'truncated' => bool]`,
     * newest entry first.
     *
     * @return Generator<int, array{lines: list<string>, truncated: bool}>
     */
    public function entriesBackward(string $path, ?int $before = null): Generator
    {
        /** @var list<string> $buffer bottom-up (reversed) continuation lines */
        $buffer = [];
        $bytes = 0;
        $truncated = false;

        foreach ($this->linesBackward($path, $before) as $offset => $line) {
            if (LogParser::isHeader($line)) {
                $lines = array_reverse($buffer);
                array_unshift($lines, $line);
                while (count($lines) > 1 && trim((string) end($lines)) === '') {
                    array_pop($lines);
                }

                yield $offset => ['lines' => $lines, 'truncated' => $truncated];

                $buffer = [];
                $bytes = 0;
                $truncated = false;

                continue;
            }

            if ($buffer === [] && trim($line) === '') {
                continue; // trailing blank lines
            }

            $buffer[] = $line;
            $bytes += strlen($line) + 1;

            // Bound memory per entry: drop the bottom-most lines (end of a huge trace).
            while ($bytes > $this->maxEntryBytes && count($buffer) > 1) {
                $bytes -= strlen((string) array_shift($buffer)) + 1;
                $truncated = true;
            }
        }

        if ($buffer !== []) {
            // Text at the very top of the file without a header (e.g. rotated mid-entry).
            yield 0 => ['lines' => array_reverse($buffer), 'truncated' => $truncated];
        }
    }

    /**
     * Cheap entry-count estimate: sample the last 256 KB and extrapolate.
     */
    public function estimateEntries(string $path, int $size): int
    {
        if ($size === 0) {
            return 0;
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return 0;
        }

        try {
            $sample = min($size, 256 * 1024);
            fseek($fh, $size - $sample);
            $data = (string) fread($fh, $sample);
        } finally {
            fclose($fh);
        }

        $count = preg_match_all(LogParser::HEADER_MULTILINE, $data);
        if (! $count) {
            return 0;
        }

        return (int) round($size * $count / max(1, strlen($data)));
    }

    /** @param resource $fh */
    private function findLineStart($fh, int $pos): int
    {
        while ($pos > 0) {
            $read = min($this->chunkSize, $pos);
            $pos -= $read;
            fseek($fh, $pos);
            $buf = (string) fread($fh, $read);
            $nl = strrpos($buf, "\n");
            if ($nl !== false) {
                return $pos + $nl + 1;
            }
        }

        return 0;
    }
}
