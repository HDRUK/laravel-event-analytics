<?php

namespace Hdruk\EventAnalytics\Http\Middleware;

use Closure;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Http\Concerns\TracksAfterResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `track-event:{key}` or `track-event:{key},{key}`: route middleware that tracks the listed
 * events for each successful request to the route, after the response has been sent. Each
 * event's schema builds its properties and subject from the request and the response
 * (fromHttp() and subjectFromHttp()).
 *
 * handle() collects the route's keys on the request, as terminate() gets neither the
 * middleware's parameters nor the instance handle() ran on. A route may have several entries
 * (its group's and its own): each key is kept once, in the order listed, and the first
 * terminate() tracks them all.
 *
 * An unregistered key is Failed(unknown_event), reported (thrown in strict mode), unless
 * tracking is off; the route's other keys are still tracked, unless strict mode has thrown.
 * An entry with no key is a setup error, like an invalid config: InvalidConfigException in
 * strict mode; otherwise nothing is tracked for the route, and nothing is logged.
 */
final class TrackEvent
{
    use TracksAfterResponse;

    /** The request attribute holding the route's keys, each once, until terminate() takes them. */
    private const PENDING_KEYS = 'event-analytics.track_event_keys';

    /** The request attribute marking an entry with no key. */
    private const MISSING_KEY = 'event-analytics.track_event_missing_key';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        $request->attributes->set(self::PENDING_KEYS, array_unique([...$this->pendingKeys($request), ...$keys]));
        if ($keys === []) {
            $request->attributes->set(self::MISSING_KEY, true);
        }

        $response = $next($request);
        $this->markServed($request);

        return $response;
    }

    /**
     * Tracks every key the route listed, on the first call; later calls find none left.
     *
     * @throws InvalidConfigException in strict mode, for an entry with no key or an invalid config
     */
    public function terminate(Request $request, Response $response): void
    {
        $keys = $this->pendingKeys($request);
        $missingKey = $request->attributes->getBoolean(self::MISSING_KEY);
        $request->attributes->remove(self::PENDING_KEYS);

        $this->trackAfterResponse($request, $response, function () use ($keys, $missingKey): array {
            if ($missingKey) {
                throw new InvalidConfigException('The track-event middleware needs at least one event key: track-event:{key}.');
            }

            return $keys;
        });
    }

    /**
     * The keys handle() collected that terminate() hasn't taken yet.
     *
     * @return list<string>
     */
    private function pendingKeys(Request $request): array
    {
        $keys = $request->attributes->get(self::PENDING_KEYS);

        return is_array($keys) ? array_values(array_filter($keys, is_string(...))) : [];
    }
}
