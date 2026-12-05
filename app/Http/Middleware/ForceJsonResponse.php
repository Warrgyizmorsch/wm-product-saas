<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Make a route group answer in JSON whatever the client asked for.
 *
 * Laravel decides how to render an unauthenticated or forbidden request from the
 * Accept header: with `Accept: text/html` an API route redirects to /login and
 * renders the 403 page as HTML. A machine client that forgot the header — a
 * webhook, a misconfigured HTTP library, a browser opening the URL — then gets
 * markup where it expected a structured error body.
 *
 * Rewriting Accept before the auth middleware runs keeps the whole group on the
 * JSON contract (401 / 403 as JSON), including responses raised by the exception
 * handler rather than a controller.
 */
class ForceJsonResponse
{
    /**
     * Route paths that must always answer in JSON. Registered globally rather
     * than on the route group, because the authentication middleware is in the
     * framework's middleware priority list and would otherwise run first.
     */
    private const JSON_ONLY = [
        'api/v1/accounting/integrations/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is(...self::JSON_ONLY)) {
            $request->headers->set('Accept', 'application/json');

            // Symfony parses Accept once and caches the result, so the header
            // change alone may not be visible to expectsJson() later on.
            (function (): void {
                $this->acceptableContentTypes = null;
            })->call($request);
        }

        return $next($request);
    }
}
