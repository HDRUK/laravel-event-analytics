<?php

namespace Hdruk\EventAnalytics\Http\Middleware;

use Closure;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Http\UndefinedRoute;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * First on both of the package's routes, ahead of any configured middleware: when tracking is
 * off for the whole app, or the config is unpublished or invalid, the route answers as if it
 * didn't exist, before authentication, rate limiting or validation run.
 *
 * A gate error is reported (without an event key, as the request hasn't been read) and answered
 * the same way, in strict mode too: over HTTP, a tracking failure never becomes a 500.
 */
final class EnsureTrackingEnabled
{
    public function __construct(private readonly EventTracker $tracker) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $on = $this->tracker->trackingEnabled();
        } catch (InvalidConfigException) {
            UndefinedRoute::abort($request);
        } catch (Throwable $e) {
            report(new TrackingFailedException(null, TrackStatus::Skipped, TrackReason::GateError, $e::class));
            UndefinedRoute::abort($request);
        }

        if (! $on) {
            UndefinedRoute::abort($request);
        }

        return $next($request);
    }
}
