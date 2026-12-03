<?php

declare(strict_types=1);

use Diarsa\Logview\Http\Controllers\LogviewController;
use Diarsa\Logview\Http\Middleware\Authorize;
use Illuminate\Support\Facades\Route;

Route::group([
    'domain' => config('logview.domain'),
    'prefix' => config('logview.route_prefix', 'logview'),
    'middleware' => array_merge((array) config('logview.middleware', ['web', 'auth']), [Authorize::class]),
    'as' => 'logview.',
], static function (): void {
    Route::get('/', [LogviewController::class, 'index'])->name('index');
    Route::get('/assets/{asset}', [LogviewController::class, 'asset'])->name('asset');

    Route::get('/api/files', [LogviewController::class, 'files'])->name('files');
    Route::get('/api/entries', [LogviewController::class, 'entries'])->name('entries');
    Route::get('/api/stats', [LogviewController::class, 'stats'])->name('stats');

    Route::get('/download', [LogviewController::class, 'download'])->name('download');
    Route::post('/api/files/clear', [LogviewController::class, 'clear'])->name('clear');
    Route::delete('/api/files', [LogviewController::class, 'destroy'])->name('destroy');
});
