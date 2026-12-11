<?php

namespace Hdruk\EventAnalytics\Tests\Feature;

use Hdruk\EventAnalytics\Http\Middleware\EnsureTrackingEnabled;
use Hdruk\EventAnalytics\Http\Middleware\TrackEvent;
use Hdruk\EventAnalytics\Http\Middleware\VerifyServerToken;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Orchestra\Testbench\Attributes\DefineEnvironment;

final class RouteRegistrationTest extends TestCase
{
    private const STORE = 'api.tracked_events.store';

    private const SCHEMAS = 'api.tracked_events.schemas';

    /** The middleware alias for tracking one event on a route: `track-event:{key}`. */
    private const ALIAS = 'track-event';

    // Non-default route keys, shared by the scenarios that set them and the tests that check them.
    // Expected URIs stay literal in the tests, so they check how prefix and path are joined.

    private const CUSTOM_PREFIX = 'tracking';

    private const CUSTOM_STORE_PATH = 'events';

    private const CUSTOM_STORE_NAME = 'tracking.events.store';

    private const CUSTOM_STORE_MIDDLEWARE = ['api', 'throttle:120,1'];

    private const CUSTOM_SCHEMAS_PATH = 'events/schemas';

    private const CUSTOM_SCHEMAS_NAME = 'tracking.events.schemas';

    private const CUSTOM_SCHEMAS_MIDDLEWARE = ['web'];

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_an_unpublished_config_registers_no_routes(): void
    {
        $this->assertNull($this->route(self::STORE));
        $this->assertNull($this->route(self::SCHEMAS));
    }

    public function test_an_unpublished_config_registers_no_middleware_alias(): void
    {
        $this->assertArrayNotHasKey(self::ALIAS, $this->app['router']->getMiddleware());
    }

    #[DefineEnvironment('publishWithAnInvalidRouteKey')]
    public function test_an_invalid_config_still_registers_the_track_event_alias(): void
    {
        // The config is checked on first use, never at boot, so a route using the alias still loads.
        $this->assertSame(TrackEvent::class, $this->app['router']->getMiddleware()[self::ALIAS] ?? null);
    }

    #[DefineEnvironment('publishWithAnInvalidRouteKey')]
    public function test_an_invalid_route_key_registers_no_routes_and_the_app_still_boots(): void
    {
        $this->assertNull($this->route(self::STORE));
        $this->assertNull($this->route(self::CUSTOM_SCHEMAS_NAME));
    }

    #[DefineEnvironment('publishWithTheEventsRouteDisabled')]
    public function test_a_disabled_route_is_not_registered(): void
    {
        $this->assertNull($this->route(self::STORE));
        $this->assertNotNull($this->route(self::SCHEMAS));
    }

    #[DefineEnvironment('publishTheStub')]
    public function test_the_track_event_alias_is_registered(): void
    {
        $this->assertSame(TrackEvent::class, $this->app['router']->getMiddleware()[self::ALIAS] ?? null);
    }

    #[DefineEnvironment('publishTheStub')]
    public function test_the_schema_route_is_off_by_default(): void
    {
        $this->assertNull($this->route(self::SCHEMAS));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    #[DefineEnvironment('publishTheStub')]
    public function test_the_default_tracked_events_route_is_registered_from_the_published_config(): void
    {
        $route = $this->route(self::STORE);

        $this->assertNotNull($route);
        $this->assertSame('api/tracked_events', $route->uri());
        $this->assertSame(['POST'], $route->methods());
        $this->assertSame([EnsureTrackingEnabled::class, 'api'], $route->middleware());
    }

    #[DefineEnvironment('publishWithBothRoutesEnabled')]
    public function test_both_routes_are_registered_when_enabled(): void
    {
        $schemas = $this->route(self::SCHEMAS);

        $this->assertNotNull($this->route(self::STORE));
        $this->assertNotNull($schemas);
        $this->assertSame('api/tracked_events/schemas', $schemas->uri());
        $this->assertSame(['GET', 'HEAD'], $schemas->methods());
        // The token check always runs second, ahead of the configured middleware.
        $this->assertSame([EnsureTrackingEnabled::class, VerifyServerToken::class, 'api'], $schemas->middleware());
    }

    #[DefineEnvironment('publishWithCustomRouteKeys')]
    public function test_a_custom_prefix_path_name_and_middleware_are_used(): void
    {
        $this->assertNull($this->route(self::STORE));

        $store = $this->route(self::CUSTOM_STORE_NAME);
        $this->assertNotNull($store);
        $this->assertSame('tracking/events', $store->uri());
        $this->assertSame([EnsureTrackingEnabled::class, ...self::CUSTOM_STORE_MIDDLEWARE], $store->middleware());

        $schemas = $this->route(self::CUSTOM_SCHEMAS_NAME);
        $this->assertNotNull($schemas);
        $this->assertSame('tracking/events/schemas', $schemas->uri());
        $this->assertSame([EnsureTrackingEnabled::class, VerifyServerToken::class, ...self::CUSTOM_SCHEMAS_MIDDLEWARE], $schemas->middleware());
    }

    #[DefineEnvironment('publishWithAnEmptyPrefix')]
    public function test_an_empty_prefix_serves_the_route_from_the_root(): void
    {
        $this->assertSame('tracked_events', $this->route(self::STORE)?->uri());
    }

    #[DefineEnvironment('publishWithoutHttpKeys')]
    public function test_missing_route_keys_take_their_defaults(): void
    {
        $this->assertSame('api/tracked_events', $this->route(self::STORE)?->uri());
        $this->assertNull($this->route(self::SCHEMAS));
    }

    #[DefineEnvironment('publishWithoutTheTrackedEventsSection')]
    public function test_removing_a_route_section_does_not_disable_the_route(): void
    {
        // Its keys take their defaults, so the route stays on: only enabled => false turns it off.
        $route = $this->route(self::STORE);

        $this->assertNotNull($route);
        $this->assertSame('api/tracked_events', $route->uri());
        $this->assertSame(['POST'], $route->methods());
    }

    #[DefineEnvironment('publishWithoutRoutesInHttp')]
    public function test_a_missing_routes_key_in_a_present_http_section_takes_the_defaults(): void
    {
        $this->assertSame('api/tracked_events', $this->route(self::STORE)?->uri());
        $this->assertNull($this->route(self::SCHEMAS));
    }

    #[DefineEnvironment('publishWithAPartialRouteSection')]
    public function test_missing_keys_in_a_present_route_section_take_their_defaults_one_by_one(): void
    {
        // The section is present, so it must not replace the defaults as a whole: each missing key
        // takes its own default, and the keys that are present are kept.
        $route = $this->route(self::STORE);

        $this->assertNotNull($route);
        $this->assertSame('tracking/tracked_events', $route->uri());
        $this->assertSame([EnsureTrackingEnabled::class, 'api'], $route->middleware());
    }

    #[DefineEnvironment('publishWithAnInvalidNonRouteKey')]
    public function test_an_invalid_key_outside_the_routes_does_not_stop_the_routes_being_registered(): void
    {
        $this->assertNotNull($this->route(self::STORE));
    }

    // ── Published configs, set before the provider boots ─────────────────────

    protected function publishTheStub($app): void
    {
        $this->publishRoutes($app);
    }

    protected function publishWithAnInvalidRouteKey($app): void
    {
        $this->publishRoutes($app, trackedEvents: ['path' => 'not valid'], schemas: ['enabled' => true, 'name' => self::CUSTOM_SCHEMAS_NAME]);
    }

    protected function publishWithTheEventsRouteDisabled($app): void
    {
        $this->publishRoutes($app, trackedEvents: ['enabled' => false], schemas: ['enabled' => true]);
    }

    protected function publishWithBothRoutesEnabled($app): void
    {
        $this->publishRoutes($app, schemas: ['enabled' => true]);
    }

    protected function publishWithCustomRouteKeys($app): void
    {
        $this->publishRoutes(
            $app,
            trackedEvents: [
                'prefix' => self::CUSTOM_PREFIX,
                'path' => self::CUSTOM_STORE_PATH,
                'name' => self::CUSTOM_STORE_NAME,
                'middleware' => self::CUSTOM_STORE_MIDDLEWARE,
            ],
            schemas: [
                'enabled' => true,
                'prefix' => self::CUSTOM_PREFIX,
                'path' => self::CUSTOM_SCHEMAS_PATH,
                'name' => self::CUSTOM_SCHEMAS_NAME,
                'middleware' => self::CUSTOM_SCHEMAS_MIDDLEWARE,
            ],
        );
    }

    protected function publishWithAnEmptyPrefix($app): void
    {
        $this->publishRoutes($app, trackedEvents: ['prefix' => '']);
    }

    protected function publishWithoutHttpKeys($app): void
    {
        $this->publish(Arr::except(self::stub(), 'http'), $app);
    }

    protected function publishWithoutTheTrackedEventsSection($app): void
    {
        $config = self::stub();
        unset($config['http']['routes']['tracked_events']);
        $this->publish($config, $app);
    }

    protected function publishWithoutRoutesInHttp($app): void
    {
        $config = self::stub();
        unset($config['http']['routes']);
        $this->publish($config, $app);
    }

    protected function publishWithAPartialRouteSection($app): void
    {
        $config = self::stub();
        $config['http']['routes']['tracked_events'] = ['enabled' => true, 'prefix' => self::CUSTOM_PREFIX];
        $this->publish($config, $app);
    }

    protected function publishWithAnInvalidNonRouteKey($app): void
    {
        $config = self::stub();
        $config['events'][self::STUB_EVENT]['channel'] = self::STRING_CHANNEL;
        $config['global']['tracking_enabled'] = 'yes';
        $this->publish($config, $app);
    }

    /**
     * Publishes the stub with the given keys of each route section replaced; the rest keep the
     * stub's values.
     *
     * @param  array<string, mixed>  $trackedEvents
     * @param  array<string, mixed>  $schemas
     */
    private function publishRoutes($app, array $trackedEvents = [], array $schemas = []): void
    {
        $config = self::stub();
        $routes = &$config['http']['routes'];
        $routes['tracked_events'] = array_replace($routes['tracked_events'], $trackedEvents);
        $routes['schemas'] = array_replace($routes['schemas'], $schemas);

        $this->publish($config, $app);
    }

    private function route(string $name): ?Route
    {
        $routes = $this->app['router']->getRoutes();
        $routes->refreshNameLookups();

        return $routes->getByName($name);
    }
}
