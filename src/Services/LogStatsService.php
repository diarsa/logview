<?php

declare(strict_types=1);

namespace Diarsa\Logview\Services;

use Diarsa\Logview\Support\LogFile;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Counts entries per level with a forward, incremental, time-boxed scan.
 *
 * Progress (byte position + counts) is cached, so a 2 GB file is counted
 * across several requests and later requests only scan newly appended bytes.
 */
final class LogStatsService
{
    public function __construct(
        private readonly Cache $cache,
        private readonly float $maxSeconds = 5.0,
    ) {
    }

    /**
     * @return array{counts: array<string, int>, total: int, complete: bool, scanned: int, size: int}
     */
    public function levels(LogFile $file): array
    {
        $key = 'logview:stats:' . sha1($file->path);
        $fingerprint = $this->fingerprint($file->path);

        $state = $this->cache->get($key);
        if (! is_array($state) || ($state['fingerprint'] ?? null) !== $fingerprint || ($state['pos'] ?? 0) > $file->size) {
            $state = [
                'fingerprint' => $fingerprint,
                'pos' => 0,
                'line_start' => true,
                'counts' => array_fill_keys(LogParser::LEVELS, 0),
            ];
        }

        if ($state['pos'] < $file->size && ($fh = @fopen($file->path, 'rb')) !== false) {
            try {
                fseek($fh, $state['pos']);
                $deadline = microtime(true) + $this->maxSeconds;
                $atLineStart = $state['line_start'];
                $i = 0;

                while (($line = fgets($fh, 8192)) !== false) {
                    if ($atLineStart && $line[0] === '[' && preg_match(LogParser::HEADER, rtrim($line, "\r\n"), $m)) {
                        $level = strtoupper($m[3]);
                        $state['counts'][$level] = ($state['counts'][$level] ?? 0) + 1;
                    }
                    $atLineStart = str_ends_with($line, "\n");

                    if ((++$i & 1023) === 0 && microtime(true) > $deadline) {
                        break;
                    }
                }

                $state['pos'] = (int) ftell($fh);
                $state['line_start'] = $atLineStart;
            } finally {
                fclose($fh);
            }

            $this->cache->put($key, $state, now()->addDays(7));
        }

        return [
            'counts' => $state['counts'],
            'total' => array_sum($state['counts']),
            'complete' => $state['pos'] >= $file->size,
            'scanned' => $state['pos'],
            'size' => $file->size,
        ];
    }

    public function forget(LogFile $file): void
    {
        $this->cache->forget('logview:stats:' . sha1($file->path));
    }

    /** Detects rotation/truncation: inode + hash of the first 512 bytes. */
    private function fingerprint(string $path): string
    {
        $head = '';
        if (($fh = @fopen($path, 'rb')) !== false) {
            $head = (string) fread($fh, 512);
            fclose($fh);
        }

        return (@fileinode($path) ?: 0) . ':' . md5($head);
    }
}
