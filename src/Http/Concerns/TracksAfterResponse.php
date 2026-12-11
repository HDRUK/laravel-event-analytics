<?php

namespace Hdruk\EventAnalytics\Http\Concerns;

use Carbon\CarbonImmutable;
use Closure;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Hdruk\EventAnalytics\Tracking\TrackingContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What both tracking middleware share. handle() records when the response was served and does
 * nothing else; terminate() does the rest after the response has been sent, so tracking never
 * adds to the response time and never changes the response.
 *
 * Laravel gives terminate() a fresh instance and no middleware parameters, so what handle()
 * learns travels on the request's attributes.
 */
trait TracksAfterResponse
{
    /** The request attribute holding when the response was served: each row's created_at. */
    private const SERVED_AT = 'event-analytics.served_at';

    /**
     * Records the time after the route has run. It is one value per request: with several
     * tracking middleware on a route, the last to finish sets it, microseconds after the others,
     * and every row from the request shares it.
     */
    private function markServed(Request $request): void
    {
        $request->attributes->set(self::SERVED_AT, CarbonImmutable::now());
    }

    /**
     * Tracks each event $events gives, if handle() ran and the response was successful (2xx) or
     * a redirect (3xx). Otherwise the route's action didn't happen, so nothing is done, and
     * nothing is reported.
     *
     * The config is validated only once an event is found. While it is unpublished or invalid,
     * nothing is written, and InvalidConfigException is thrown only in strict mode. Anything
     * else that goes wrong, including an error while validating, is handled by the tracker:
     * reported, or thrown in strict mode.
     *
     * @param  Closure(): list<string>  $events  the keys of the events to track
     *
     * @throws InvalidConfigException|TrackingFailedException in strict mode
     */
    private function trackAfterResponse(Request $request, Response $response, Closure $events): void
    {
        $servedAt = $request->attributes->get(self::SERVED_AT);
        if ($response->getStatusCode() >= 400 || ! $servedAt instanceof CarbonImmutable) {
            return;
        }

        $tracker = app(EventTracker::class);

        try {
            try {
                $keys = $events();
            } catch (InvalidConfigException $e) {
                throw $e;
            } catch (Throwable $e) {
                $tracker->failedBeforeEvent($e);

                return;
            }

            // One context for every event, so the response body is decoded at most once.
            $context = new TrackingContext($request, $response);
            foreach ($keys as $key) {
                $tracker->trackFromHttp($key, $context, $servedAt);
            }
        } catch (InvalidConfigException $e) {
            if ($tracker->strict()) {
                throw $e;
            }
        }
    }
}
