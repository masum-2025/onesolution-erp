<?php

namespace App\Platform\Demo\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A demo account looks and never changes anything (RELEASE-2): every request
 * that is not a read is refused, whatever the screen shows. Only signing out,
 * choosing the company to look at, and opening another demo stay open.
 */
class DemoReadOnly
{
    private const OPEN = ['session/logout', 'session/context', 'api/auth/logout', 'api/auth/context', 'demo/*'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || $request->is(...self::OPEN)) {
            return $next($request);
        }
        $user = Auth::guard('web')->user() ?? Auth::guard('sanctum')->user();
        if ($user !== null && $user->is_demo) {
            return response()->json(['message' => __('demo.read_only'), 'code' => 'demo_read_only'], 403);
        }

        return $next($request);
    }
}
