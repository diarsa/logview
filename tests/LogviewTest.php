<?php

declare(strict_types=1);

namespace Diarsa\Logview\Tests;

use Diarsa\Logview\Services\LogStreamReader;

final class LogviewTest extends TestCase
{
    private function sampleLog(): string
    {
        return <<<'LOG'
[2025-01-01 10:00:00] local.INFO: first entry {"user_id":1,"password":"hunter2"}
[2025-01-01 10:05:00] local.ERROR: Table missing {"userId":7,"exception":"[object] (Illuminate\\Database\\QueryException(code: 42S02): SQLSTATE[42S02]: Base table not found
(SQL: select * from `x`) at /app/vendor/laravel/framework/src/Connection.php:829)
[stacktrace]
#0 /app/vendor/laravel/framework/src/Connection.php(783): runQueryCallback()
#1 /app/app/Http/Controllers/HomeController.php(20): get()
#2 {main}
"}
[2025-01-02 08:00:00] production.WARNING: token=abc123 Payload {"a":[1,2]}
LOG . "\n";
    }

    public function test_reads_entries_backwards_with_cursor(): void
    {
        file_put_contents($this->logDir . '/laravel.log', $this->sampleLog());

        $page1 = $this->getJson('/logview/api/entries?file=laravel.log&per_page=2')->assertOk()->json();
        $this->assertSame(['WARNING', 'ERROR'], array_column($page1['data'], 'level'));
        $this->assertTrue($page1['meta']['has_more']);

        $page2 = $this->getJson('/logview/api/entries?file=laravel.log&per_page=2&cursor=' . $page1['meta']['next_cursor'])->json();
        $this->assertSame(['INFO'], array_column($page2['data'], 'level'));
        $this->assertFalse($page2['meta']['has_more']);
    }

    public function test_parses_exception_trace_context_and_masks(): void
    {
        file_put_contents($this->logDir . '/laravel.log', $this->sampleLog());
        $data = $this->getJson('/logview/api/entries?file=laravel.log')->json('data');

        [$warn, $err, $info] = $data;
        $this->assertSame('Illuminate\Database\QueryException', $err['exception']['class']);
        $this->assertStringContainsString('(SQL: select', $err['exception']['message']);
        $this->assertSame(829, $err['exception']['line']);
        $this->assertSame(['userId' => 7], $err['context']);
        $this->assertCount(3, $err['stack_trace']);
        $this->assertSame(1, $err['app_frames']);

        $this->assertSame('********', $info['context']['password']);
        $this->assertStringNotContainsString('hunter2', $info['raw']);
        $this->assertStringNotContainsString('abc123', $warn['raw']);
        $this->assertSame(['a' => [1, 2]], $warn['context']);
    }

    public function test_filters_level_search_and_dates(): void
    {
        file_put_contents($this->logDir . '/laravel.log', $this->sampleLog());

        $this->assertSame(['ERROR'], array_column($this->getJson('/logview/api/entries?file=laravel.log&levels[]=error')->json('data'), 'level'));
        $this->assertSame(['ERROR'], array_column($this->getJson('/logview/api/entries?file=laravel.log&q=base+table')->json('data'), 'level'));
        $this->assertSame([], $this->getJson('/logview/api/entries?file=laravel.log&q=hunter2')->json('data'));
        $this->assertSame(['INFO', ], array_column($this->getJson('/logview/api/entries?file=laravel.log&to=2025-01-01T10:01')->json('data'), 'level'));
        $this->assertSame(['WARNING'], array_column($this->getJson('/logview/api/entries?file=laravel.log&from=2025-01-02')->json('data'), 'level'));
    }

    public function test_path_traversal_is_blocked(): void
    {
        file_put_contents($this->logDir . '/../lv-secret.log', 'secret');
        foreach (['../lv-secret.log', '/etc/passwd', 'sub/../../lv-secret.log', '.env', "laravel.log\0"] as $bad) {
            $this->getJson('/logview/api/entries?file=' . urlencode($bad))->assertNotFound();
        }
        @unlink($this->logDir . '/../lv-secret.log');
    }

    public function test_lists_subfolders_stats_and_actions(): void
    {
        file_put_contents($this->logDir . '/sub/daily-2025-01-01.log', $this->sampleLog());
        $this->getJson('/logview/api/files')->assertOk()->assertJsonPath('data.0.id', 'sub/daily-2025-01-01.log');
        $this->getJson('/logview/api/stats?file=sub/daily-2025-01-01.log')
            ->assertJsonPath('data.counts.ERROR', 1)->assertJsonPath('data.total', 3)->assertJsonPath('data.complete', true);
        $this->get('/logview/download?file=sub/daily-2025-01-01.log')->assertOk();
        $this->postJson('/logview/api/files/clear', ['file' => 'sub/daily-2025-01-01.log'])->assertOk();
        $this->assertSame(0, filesize($this->logDir . '/sub/daily-2025-01-01.log'));
        $this->deleteJson('/logview/api/files', ['file' => 'sub/daily-2025-01-01.log'])->assertOk();
        $this->assertFileDoesNotExist($this->logDir . '/sub/daily-2025-01-01.log');
    }

    public function test_bundled_assets_are_served_without_cdn(): void
    {
        $html = $this->get('/logview')->assertOk()->getContent();
        $this->assertStringNotContainsString('cdn.', $html);
        $this->assertStringContainsString('/logview/assets/tailwindcss-3.4.17.js', $html);

        $this->get('/logview/assets/tailwindcss-3.4.17.js')->assertOk()->assertHeader('Content-Type', 'application/javascript; charset=UTF-8');
        $this->get('/logview/assets/alpinejs-3.14.8.min.js')->assertOk();
        $this->get('/logview/assets/..%2F..%2Fcomposer.json')->assertNotFound();
        $this->get('/logview/assets/evil.js')->assertNotFound();
    }

    public function test_index_page_renders(): void
    {
        $this->get('/logview')->assertOk()->assertSee('logview()', false);
    }

    public function test_gate_denies_by_default_outside_local(): void
    {
        \Illuminate\Support\Facades\Gate::define('viewLogview', fn ($user = null): bool => false);
        $this->get('/logview')->assertForbidden();
    }

    public function test_large_file_memory_stays_flat(): void
    {
        $path = $this->logDir . '/big.log';
        $fh = fopen($path, 'wb');
        $block = '';
        for ($i = 0; $i < 2000; $i++) {
            $block .= "[2025-01-01 10:00:00] local.ERROR: boom {$i}\n#0 /app/vendor/x.php(1): y()\n#1 {main}\n";
        }
        for ($j = 0; $j < 300; $j++) { fwrite($fh, $block); } // ~60 MB
        fwrite($fh, '[2025-01-01 10:00:00] local.INFO: ' . str_repeat('x', 3_000_000) . "\n"); // 3 MB single line
        fclose($fh);

        $reader = new LogStreamReader(65536, 524288);
        $before = memory_get_usage();
        $n = 0;
        foreach ($reader->entriesBackward($path) as $offset => $entry) {
            if (++$n === 1) {
                $this->assertStringContainsString('[line truncated]', $entry['lines'][0]);
            }
            if ($n > 50000) break;
        }
        $this->assertLessThan(8 * 1024 * 1024, memory_get_usage() - $before);
        $this->assertGreaterThan(50000, $n);
    }
}
