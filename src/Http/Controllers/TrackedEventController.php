<?php

namespace Hdruk\EventAnalytics\Http\Controllers;

/**
 * POST endpoint for interaction events. Not built yet: every request gets a 404.
 */
final class TrackedEventController
{
    public function __invoke(): never
    {
        abort(404);
    }
}
