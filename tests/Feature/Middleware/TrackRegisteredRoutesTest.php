<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Middleware;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Http\Middleware\TrackRegisteredRoutes;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CountingConfigValidator;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\DatasetsListedSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\DB;

/**
 * TrackRegisteredRoutes, added to the global middleware as a host does: it tracks the events
 * whose `routes` patterns match the route's name. Its cost on an untracked route is capped, so
 * there it does an in-memory lookup and nothing else (the timing budgets are in the performance
 * group; these are the structural parts, which run everywhere).
 */
final class TrackRegisteredRoutesTest extends MiddlewareTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->trackRoutesGlobally();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_an_unnamed_route_is_ignored(): void
    {
        $this->indexRoute([], name: null);

        $this->getJson(self::URI)->assertOk();

        $this->assertSame(0, DatasetsListedSchema::$extractions);
        $this->assertNothingHappened();
    }

    public function test_an_untracked_route_runs_no_query_and_never_validates_the_config(): void
    {
        $this->app->instance(ConfigValidator::class, $validator = new CountingConfigValidator);
        $this->indexRoute([], name: 'datasets.untracked');
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->getJson(self::URI)->assertOk();
        $this->getJson(self::URI)->assertOk();

        $this->assertSame([0, 0], [$queries, $validator->fullValidations]);
        $this->assertNothingHappened();
    }

    public function test_the_route_index_is_built_once_per_process(): void
    {
        $this->indexRoute([], name: 'datasets.untracked');
        $this->getJson(self::URI)->assertOk();

        // A pattern added after the first lookup isn't seen: the index isn't built again.
        $this->publishWithEvent([], [self::EVENT => ['routes' => ['datasets.untracked']]]);
        $this->getJson(self::URI)->assertOk();

        $this->assertSame([], $this->rows());
    }

    public function test_a_response_given_before_routing_is_ignored(): void
    {
        // A CORS preflight is answered by Laravel's global middleware, with no route matched.
        config(['cors.paths' => ['*']]);
        // First in the global middleware, ahead of the CORS middleware, so its handle() runs.
        $kernel = $this->app->make(Kernel::class);
        $kernel->setGlobalMiddleware([TrackRegisteredRoutes::class, ...array_values(array_diff($kernel->getGlobalMiddleware(), [TrackRegisteredRoutes::class]))]);
        $this->indexRoute([]);

        $this->call('OPTIONS', self::URI, server: ['HTTP_ORIGIN' => 'https://example.org', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET'])->assertNoContent();

        $this->assertNothingHappened();
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_a_named_route_writes_the_matching_event(): void
    {
        $this->indexRoute([]);

        $this->getJson(self::URI.'?filter[licence]=open')->assertOk()->assertExactJson(self::INDEX_BODY);

        $this->assertSame([...self::INDEX_PROPERTIES, 'filter_keys' => ['licence']], $this->storedProperties());
    }

    public function test_every_event_matching_the_route_is_written_each_once(): void
    {
        // An exact name and a wildcard for one event, and a wildcard for another.
        $this->publishWithEvent([], [
            self::EVENT => ['routes' => [self::ROUTE, 'datasets.*']],
            'datasets.browsed' => ['schema' => DatasetsListedSchema::class, 'routes' => ['datasets.*']],
        ]);
        $this->indexRoute([]);

        $this->getJson(self::URI)->assertOk();

        $this->assertSame(['listed', 'browsed'], array_map(fn ($row) => $row->event, $this->rows()));
    }

    public function test_the_signed_in_user_is_the_causer(): void
    {
        $user = User::create();
        $this->indexRoute([]);

        $this->actingAs($user)->getJson(self::URI)->assertOk();

        $this->assertSame([User::class, $user->getKey()], [$this->row()->causer_type, $this->row()->causer_id]);
    }
}
