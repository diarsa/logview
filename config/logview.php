<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Enable / Disable
    |--------------------------------------------------------------------------
    | Set to false to completely skip registering routes (e.g. on a public
    | production node). The Gate check below still applies when enabled.
    */
    'enabled' => env('LOGVIEW_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Routing
    |--------------------------------------------------------------------------
    | route_prefix : URL prefix, the UI lives at /{route_prefix}.
    | domain       : optional sub-domain (e.g. "admin.example.com"), null = any.
    | middleware   : stack applied to every route. The package always appends
    |                its own Authorize middleware which checks the
    |                `viewLogview` Gate (same idea as Horizon / Telescope).
    */
    'route_prefix' => env('LOGVIEW_PREFIX', 'logview'),

    'domain' => env('LOGVIEW_DOMAIN'),

    'middleware' => ['web', 'auth'],

    /*
    |--------------------------------------------------------------------------
    | Log Storage
    |--------------------------------------------------------------------------
    | path    : root directory. Every file request is resolved with realpath()
    |           and MUST stay inside this directory (path-traversal safe).
    | include : glob patterns (matched against the file name) that are listed.
    | exclude : glob patterns matched against the relative path AND the file
    |           name, e.g. 'private/*', 'laravel-secret.log', 'archive/*'.
    */
    'path' => storage_path('logs'),

    'include' => ['*.log', '*.log.*', '*.txt'],

    'exclude' => [
        // 'private/*',
    ],

    /*
    |--------------------------------------------------------------------------
    | Pagination & Performance
    |--------------------------------------------------------------------------
    | per_page         : default entries per page (max_per_page caps ?per_page).
    | chunk_size       : bytes read per fseek() step when reading backwards.
    | max_entry_bytes  : a single entry larger than this is truncated so one
    |                    monstrous line can never exhaust memory.
    | search.max_scan_bytes / search.max_seconds :
    |                    per-request budget for server-side stream search. When
    |                    exceeded the response returns `partial: true` and a
    |                    cursor so the UI can "continue searching" — no timeouts.
    | stats.max_seconds : budget for counting levels; counting is incremental
    |                    and cached, so it resumes where it stopped.
    */
    'per_page' => 25,

    'max_per_page' => 200,

    'chunk_size' => 64 * 1024,

    'max_entry_bytes' => 512 * 1024,

    'search' => [
        'max_scan_bytes' => 128 * 1024 * 1024,
        'max_seconds' => 8.0,
    ],

    'stats' => [
        'max_seconds' => 5.0,
        'cache_store' => null, // null = default cache store
    ],

    /*
    |--------------------------------------------------------------------------
    | Destructive / Export Actions
    |--------------------------------------------------------------------------
    */
    'allow_download' => true,

    'allow_clear' => true,

    'allow_delete' => true,

    /*
    |--------------------------------------------------------------------------
    | Stack Trace Display
    |--------------------------------------------------------------------------
    | Frames whose path contains one of these fragments are "vendor" frames and
    | are collapsed by default so you can focus on your own app/ code.
    */
    'vendor_paths' => ['/vendor/', '\\vendor\\'],

    /*
    |--------------------------------------------------------------------------
    | Sensitive Data Masking
    |--------------------------------------------------------------------------
    | Applied server side BEFORE anything is sent to the browser (and before
    | keyword matching, so masked values cannot be probed via search).
    |
    | keys     : context keys (case-insensitive, substring match) whose values
    |            are replaced in decoded JSON context.
    | patterns : regex => replacement, applied to the raw text of every entry.
    */
    'mask' => [
        'enabled' => true,

        'replacement' => '********',

        'keys' => [
            'password', 'passwd', 'secret', 'token', 'authorization',
            'api_key', 'apikey', 'cookie', 'credit_card', 'cvv',
        ],

        'patterns' => [
            // "password":"value"   (JSON / context)
            '/("[\w.-]*(?:password|passwd|pwd|secret|token|api[_-]?key|authorization|cookie)[\w.-]*"\s*:\s*")((?:[^"\\\\]|\\\\.)*)(")/i' => '$1********$3',
            // password=value  token: value   (query strings, headers, dumps)
            '/\b([\w-]*(?:password|passwd|pwd|secret|token|api[_-]?key)\s*[=:]\s*)([^\s&,;"\']+)/i' => '$1********',
            // Authorization: Bearer xxx / Basic xxx
            '/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/' => '$1 ********',
        ],
    ],
];
