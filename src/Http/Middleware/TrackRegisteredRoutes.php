<?php

namespace Hdruk\EventAnalytics\Http\Middleware;

use Closure;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Http\Concerns\TracksAfterResponse;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tracks the events whose `routes` patterns match the route's name, for each successful request,
 * after the response has been sent. Not added to any middleware group: a host adds it globally
 * or to a group.
 *
 * It may run on every request, so on a route no event tracks (or one with no name) it does an
 * in-memory lookup and nothing else: no query, no config validation, no logging.
 */
final class TrackRegisteredRoutes
{
    use TracksAfterResponse;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $this->markServed($request);

        return $response;
    }

    /**
     * @throws InvalidConfigException in strict mode, on a tracked route
     */
    public function terminate(Request $request, Response $response): void
    {
        $this->trackAfterResponse($request, $response, function () use ($request): array {
            $name = $request->route()?->getName();

            return $name === null ? [] : array_map(
                fn (EventDefinition $definition): string => $definition->key,
                app(EventRegistry::class)->forRouteName($name),
            );
        });
    }
}
