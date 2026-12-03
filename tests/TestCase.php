<?php

declare(strict_types=1);

namespace Diarsa\Logview\Tests;

use Diarsa\Logview\LogviewServiceProvider;
use Illuminate\Support\Facades\Gate;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewLogview', fn ($user = null): bool => true);
    }

    protected function getPackageProviders($app): array
    {
        return [LogviewServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->logDir = sys_get_temp_dir() . '/logview-test-' . bin2hex(random_bytes(4));
        mkdir($this->logDir . '/sub', 0777, true);
        $app['config']->set('logview.path', $this->logDir);
        $app['config']->set('logview.middleware', ['web']);
        $app['config']->set('logview.chunk_size', 128); // force many chunk boundaries
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->logDir));
        parent::tearDown();
    }
}
