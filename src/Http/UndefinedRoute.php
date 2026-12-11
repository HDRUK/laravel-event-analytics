<?php

namespace Hdruk\EventAnalytics\Http;

use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use LogicException;

/**
 * The 404 the host gives a route that doesn't exist, for every 404 the package's routes give:
 * tracking off, a driver error, a missing subject or a failed ability check. Callers then can't
 * tell the route exists, or why it refused.
 *
 * Laravel's own router produces it: the request is matched against an empty route collection,
 * which throws the same NotFoundHttpException, with the same message, as an unknown URL.
 * abort(404) would not do: its JSON body has an empty message, where an unknown URL's names the
 * path.
 */
final class UndefinedRoute
{
    public static function abort(Request $request): never
    {
        (new RouteCollection)->match($request);

        // match() always throws for an empty collection; this only gives the method its never type.
        throw new LogicException('An empty route collection matched a request.');
    }

    /**
     * Reports a tracking failure, never with its cause (whose message can hold input or SQL), and
     * answers with the undefined-route 404: over HTTP, a failure never becomes a 500, in strict
     * mode too.
     */
    public static function afterFailure(Request $request, TrackingFailedException $e): never
    {
        report(new TrackingFailedException($e->key, $e->status, $e->reason, $e->causeClass));

        self::abort($request);
    }
}
