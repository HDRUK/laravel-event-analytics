<?php

namespace Hdruk\EventAnalytics\Http\Middleware;

use Closure;
use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Http\UndefinedRoute;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second on the schema route, after EnsureTrackingEnabled and ahead of any configured
 * middleware: only a caller sending the configured token in the X-Event-Analytics-Token header
 * gets past it. Anyone else gets the undefined-route 404, so the route looks absent to them.
 *
 * With no token configured (null or empty), the route fails closed: every request gets the 404.
 * The token is read from the config, never from env(), so it still works after config:cache.
 */
final class VerifyServerToken
{
    public const HEADER = 'X-Event-Analytics-Token';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = ConfigDefaults::read('http.routes.schemas.token');
        $sent = $request->header(self::HEADER);

        if (! is_string($token) || $token === '' || ! is_string($sent) || ! hash_equals($token, $sent)) {
            UndefinedRoute::abort($request);
        }

        return $next($request);
    }
}
