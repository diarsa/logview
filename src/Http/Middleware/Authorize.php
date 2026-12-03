<?php

declare(strict_types=1);

namespace Diarsa\Logview\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class Authorize
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Gate::forUser($request->user())->check('viewLogview')) {
            abort(403, 'You are not authorized to view logs.');
        }

        return $next($request);
    }
}
