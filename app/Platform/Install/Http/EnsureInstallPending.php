<?php

namespace App\Platform\Install\Http;

use App\Platform\Install\Installation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The installer exists only until the copy is installed; afterwards it is a 404,
 * so nobody can run it again on a live server.
 */
class EnsureInstallPending
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app(Installation::class)->pending()) {
            return response('Not Found', 404)->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        return $next($request);
    }
}
