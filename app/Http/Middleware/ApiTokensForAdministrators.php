<?php

namespace App\Http\Middleware;

use App\Support\ApiTokenAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the API tokens page to the people ApiTokenAccess allows. Jetstream registers the page itself, so the rule
 * sits on the web group and looks at the route's name; every other page passes straight through.
 */
class ApiTokensForAdministrators
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('api-tokens.*') && $request->user() !== null && ! ApiTokenAccess::allows($request->user())) {
            abort(403, 'API tokens are managed by the workspace owner or an administrator.');
        }

        return $next($request);
    }
}
