<?php

namespace Hdruk\EventAnalytics\Http\Concerns;

use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Http\UndefinedRoute;
use Illuminate\Http\Request;

/**
 * What the package's two routes share: how a tracking failure is answered.
 */
trait HandlesTrackedEventRequests
{
    /**
     * Reports a tracking failure, never with its cause (whose message can hold input), and
     * answers with the undefined-route 404.
     */
    private function reportFailureAsNotFound(Request $request, TrackingFailedException $e): never
    {
        report(new TrackingFailedException($e->key, $e->status, $e->reason, $e->causeClass));

        UndefinedRoute::abort($request);
    }
}
