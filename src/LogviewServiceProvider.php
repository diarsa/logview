<?php

declare(strict_types=1);

namespace Diarsa\Logview;

use Diarsa\Logview\Services\LogFileRepository;
use Diarsa\Logview\Services\LogParser;
use Diarsa\Logview\Services\LogStatsService;
use Diarsa\Logview\Services\LogStreamReader;
use Diarsa\Logview\Support\Masker;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class LogviewServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/logview.php', 'logview');

        $this->app->singleton(LogFileRepository::class, static fn (Application $app): LogFileRepository => new LogFileRepository(
            (string) config('logview.path', storage_path('logs')),
            (array) config('logview.include', ['*.log']),
            (array) config('logview.exclude', []),
        ));

        $this->app->singleton(LogStreamReader::class, static fn (): LogStreamReader => new LogStreamReader(
            (int) config('logview.chunk_size', 65536),
            (int) config('logview.max_entry_bytes', 524288),
        ));

        $this->app->singleton(Masker::class, static fn (): Masker => new Masker(
            (bool) config('logview.mask.enabled', true),
            (array) config('logview.mask.patterns', []),
            (array) config('logview.mask.keys', []),
            (string) config('logview.mask.replacement', '********'),
        ));

        $this->app->singleton(LogParser::class, static fn (Application $app): LogParser => new LogParser(
            $app->make(Masker::class),
            (array) config('logview.vendor_paths', ['/vendor/']),
            $app->basePath(),
        ));

        $this->app->singleton(LogStatsService::class, static fn (Application $app): LogStatsService => new LogStatsService(
            $app['cache']->store(config('logview.stats.cache_store')),
            (float) config('logview.stats.max_seconds', 5.0),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/logview.php' => config_path('logview.php'),
            ], 'logview-config');

            $this->publishes([
                __DIR__ . '/../resources/views' => resource_path('views/vendor/logview'),
            ], 'logview-views');
        }

        if (! config('logview.enabled', true)) {
            return;
        }

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'logview');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        }

        $this->defineDefaultGate();
    }

    /**
     * Default policy: only the "local" environment may open the viewer.
     * Override it in your App/AuthServiceProvider exactly like Horizon:
     *
     *   Gate::define('viewLogview', fn ($user) => in_array($user->email, [...]));
     *
     * Defined after boot so an application definition always wins.
     */
    private function defineDefaultGate(): void
    {
        $this->app->booted(function (): void {
            if (! Gate::has('viewLogview')) {
                Gate::define('viewLogview', fn ($user = null): bool => $this->app->environment('local'));
            }
        });
    }
}
