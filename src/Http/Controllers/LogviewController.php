<?php

declare(strict_types=1);

namespace Diarsa\Logview\Http\Controllers;

use Diarsa\Logview\Services\LogFileRepository;
use Diarsa\Logview\Services\LogParser;
use Diarsa\Logview\Services\LogStatsService;
use Diarsa\Logview\Services\LogStreamReader;
use Diarsa\Logview\Support\LogFile;
use Diarsa\Logview\Support\Masker;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class LogviewController extends Controller
{
    public function __construct(
        private readonly LogFileRepository $files,
        private readonly LogStreamReader $reader,
        private readonly LogParser $parser,
        private readonly LogStatsService $stats,
        private readonly Masker $masker,
    ) {
    }

    /**
     * Serves the bundled front-end libraries (resources/dist) so the UI works
     * offline / on intranets without any CDN. Whitelisted names only.
     */
    public function asset(string $asset): BinaryFileResponse
    {
        $allowed = [
            'tailwindcss-3.4.17.js',
            'alpinejs-3.14.8.min.js',
        ];
        abort_unless(in_array($asset, $allowed, true), 404);

        $response = response()->file(__DIR__ . '/../../../resources/dist/' . $asset, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
        ]);
        $response->setPublic();
        $response->setMaxAge(31536000);
        $response->headers->addCacheControlDirective('immutable');

        return $response;
    }

    public function index(): View
    {
        return view('logview::index', [
            'config' => [
                'routes' => [
                    'files' => route('logview.files'),
                    'entries' => route('logview.entries'),
                    'stats' => route('logview.stats'),
                    'download' => route('logview.download'),
                    'clear' => route('logview.clear'),
                    'destroy' => route('logview.destroy'),
                ],
                'levels' => LogParser::LEVELS,
                'perPage' => (int) config('logview.per_page', 25),
                'allowDownload' => (bool) config('logview.allow_download', true),
                'allowClear' => (bool) config('logview.allow_clear', true),
                'allowDelete' => (bool) config('logview.allow_delete', true),
            ],
        ]);
    }

    public function files(): JsonResponse
    {
        $data = array_map(fn (LogFile $file): array => $this->fileMeta($file), $this->files->all());

        return response()->json(['data' => $data]);
    }

    public function entries(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'string', 'max:1024'],
            'cursor' => ['nullable', 'integer', 'min:0'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'levels' => ['nullable', 'array'],
            'levels.*' => ['string', 'max:20'],
            'q' => ['nullable', 'string', 'max:500'],
            'from' => ['nullable', 'string', 'max:32'],
            'to' => ['nullable', 'string', 'max:32'],
        ]);

        $file = $this->files->find($validated['file']);

        $perPage = min(
            (int) ($validated['per_page'] ?? config('logview.per_page', 25)),
            (int) config('logview.max_per_page', 200),
        );
        $levels = array_map('strtoupper', $validated['levels'] ?? []);
        $query = trim((string) ($validated['q'] ?? ''));
        $from = $this->normalizeDate($validated['from'] ?? null, false);
        $to = $this->normalizeDate($validated['to'] ?? null, true);

        $cursor = isset($validated['cursor']) ? (int) $validated['cursor'] : null;
        $start = $cursor ?? $file->size;

        $maxScan = (int) config('logview.search.max_scan_bytes', 128 * 1024 * 1024);
        $deadline = microtime(true) + (float) config('logview.search.max_seconds', 8.0);

        $results = [];
        $next = null;
        $partial = false;
        $scanned = 0;

        foreach ($this->reader->entriesBackward($file->path, $cursor) as $offset => $chunk) {
            $scanned = $start - $offset;
            $header = LogParser::header($chunk['lines'][0]);

            // Logs are chronological: once older than "from" we can stop entirely.
            if ($from !== null && $header !== null && $header['date'] < $from) {
                $next = null;
                break;
            }

            if ($this->matches($chunk['lines'], $header, $levels, $query, $to)) {
                $results[] = $this->parser->parse($chunk['lines'], $offset, $chunk['truncated']);

                if (count($results) >= $perPage) {
                    $next = $offset > 0 ? $offset : null;
                    break;
                }
            }

            if ($scanned > $maxScan || microtime(true) > $deadline) {
                $next = $offset > 0 ? $offset : null;
                $partial = $next !== null;
                break;
            }
        }

        // When the iteration ran to the top of the file there is nothing more.
        return response()->json([
            'data' => $results,
            'meta' => [
                'file' => $this->fileMeta($file, false),
                'cursor' => $cursor,
                'next_cursor' => $next,
                'has_more' => $next !== null,
                'partial' => $partial,
                'scanned_bytes' => $scanned,
            ],
        ]);
    }

    public function stats(Request $request): JsonResponse
    {
        $file = $this->files->find((string) $request->query('file', ''));

        return response()->json(['data' => $this->stats->levels($file)]);
    }

    /**
     * BinaryFileResponse streams straight from disk (chunked / X-Sendfile),
     * so even multi-GB files never pass through PHP memory.
     */
    public function download(Request $request): BinaryFileResponse
    {
        abort_unless((bool) config('logview.allow_download', true), 403);

        $file = $this->files->find((string) $request->query('file', ''));

        return response()->download($file->path, $file->name(), [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ], ResponseHeaderBag::DISPOSITION_ATTACHMENT);
    }

    public function clear(Request $request): JsonResponse
    {
        abort_unless((bool) config('logview.allow_clear', true), 403);

        $file = $this->files->find((string) $request->input('file', ''));

        $fh = @fopen($file->path, 'r+');
        abort_if($fh === false, 500, 'Unable to open file for writing.');

        try {
            flock($fh, LOCK_EX);
            ftruncate($fh, 0);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        $this->stats->forget($file);

        return response()->json(['message' => 'File cleared.']);
    }

    public function destroy(Request $request): JsonResponse
    {
        abort_unless((bool) config('logview.allow_delete', true), 403);

        $file = $this->files->find((string) $request->input('file', ''));
        $this->stats->forget($file);

        abort_unless(@unlink($file->path), 500, 'Unable to delete file.');

        return response()->json(['message' => 'File deleted.']);
    }

    /**
     * @param list<string> $lines
     * @param array{date: string, level: string}|null $header
     * @param list<string> $levels
     */
    private function matches(array $lines, ?array $header, array $levels, string $query, ?string $to): bool
    {
        if ($levels !== [] && ($header === null || ! in_array($header['level'], $levels, true))) {
            return false;
        }

        if ($to !== null && $header !== null && $header['date'] > $to) {
            return false;
        }

        if ($query === '') {
            return true;
        }

        // Cheap pre-filter on the raw text, then confirm on masked text so
        // redacted secrets can't be discovered by searching for them.
        $raw = implode("\n", $lines);
        if (stripos($raw, $query) === false) {
            return false;
        }

        return stripos($this->masker->text($raw), $query) !== false;
    }

    private function normalizeDate(?string $value, bool $endOfRange): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = str_replace('T', ' ', $value);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $value)) {
            return null;
        }

        return match (strlen($value)) {
            10 => $value . ($endOfRange ? ' 23:59:59' : ' 00:00:00'),
            16 => $value . ($endOfRange ? ':59' : ':00'),
            default => $value,
        };
    }

    /** @return array<string, mixed> */
    private function fileMeta(LogFile $file, bool $estimate = true): array
    {
        return [
            'id' => $file->id,
            'name' => $file->name(),
            'folder' => $file->folder(),
            'size' => $file->size,
            'size_human' => LogFile::humanSize($file->size),
            'modified_at' => date(DATE_ATOM, $file->modifiedAt),
            'estimated_entries' => $estimate ? $this->reader->estimateEntries($file->path, $file->size) : null,
        ];
    }
}
