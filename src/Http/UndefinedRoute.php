<?php

namespace Hdruk\EventAnalytics\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use LogicException;

/**
 * The 404 the host gives a route that doesn't exist, for every 404 the endpoint gives: tracking
 * off, a driver error, a missing subject or a failed ability check. Callers then can't tell the
 * endpoint exists, or why it refused.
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

        throw new LogicException('An empty route collection matched a request.');
    }
}
