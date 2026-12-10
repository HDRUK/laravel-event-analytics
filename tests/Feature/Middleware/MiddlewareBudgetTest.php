<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Middleware;

use Closure;
use Hdruk\EventAnalytics\Http\Middleware\TrackEvent;
use Hdruk\EventAnalytics\Http\Middleware\TrackRegisteredRoutes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The middleware timing budgets. TrackRegisteredRoutes can run on every request, so its cost on
 * an untracked route is capped, and on a tracked route the part before the response is.
 * Measured in-process with hrtime(), over RUNS requests after WARM_UP, with Xdebug off
 * (`composer test:performance`). These constants are the agreed budgets: only change them when
 * the budgets themselves change.
 */
#[Group('performance')]
final class MiddlewareBudgetTest extends MiddlewareTestCase
{
    /** p95 of handle() and terminate() together, on a route no event tracks. */
    private const UNTRACKED_P95_MS = 1.0;

    /** p95 of handle() alone, on a tracked route: the part on the response path. */
    private const TRACKED_HANDLE_P95_MS = 0.1;

    private const RUNS = 1000;

    private const WARM_UP = 50;

    public function test_an_untracked_route_costs_at_most_the_budget_at_p95(): void
    {
        $middleware = app(TrackRegisteredRoutes::class);
        $response = new JsonResponse(self::INDEX_BODY);

        $p95 = $this->p95(function (Request $request) use ($middleware, $response): void {
            $middleware->handle($request, fn (): Response => $response);
            $middleware->terminate($request, $response);
        }, 'datasets.untracked');

        $this->assertLessThanOrEqual(self::UNTRACKED_P95_MS, $p95, "p95 was {$p95} ms.");
    }

    public function test_handle_on_a_tracked_route_costs_at_most_the_budget_at_p95(): void
    {
        $routes = app(TrackRegisteredRoutes::class);
        $event = app(TrackEvent::class);
        $response = new JsonResponse(self::INDEX_BODY);

        $p95 = $this->p95(function (Request $request) use ($routes, $event, $response): void {
            $routes->handle($request, fn (): Response => $response);
            $event->handle($request, fn (): Response => $response, self::EVENT);
        }, self::ROUTE);

        $this->assertLessThanOrEqual(self::TRACKED_HANDLE_P95_MS, $p95, "p95 was {$p95} ms.");
    }

    /**
     * The 95th percentile, in milliseconds, of running $measured on a fresh request to a route of
     * this name, RUNS times after WARM_UP unmeasured runs.
     *
     * @param  Closure(Request): void  $measured
     */
    private function p95(Closure $measured, string $routeName): float
    {
        $timings = [];

        for ($run = 0; $run < self::WARM_UP + self::RUNS; $run++) {
            $request = Request::create(self::URI);
            $route = (new Route('GET', ltrim(self::URI, '/'), []))->name($routeName);
            $request->setRouteResolver(fn (): Route => $route);

            $start = hrtime(true);
            $measured($request);
            $elapsed = hrtime(true) - $start;

            if ($run >= self::WARM_UP) {
                $timings[] = $elapsed / 1_000_000;
            }
        }

        sort($timings);

        return $timings[(int) ceil(0.95 * count($timings)) - 1];
    }
}
