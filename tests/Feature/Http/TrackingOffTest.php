<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Gates\PennantTrackingGate;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Pennant\PennantServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * When tracking is off, the endpoint looks absent: EnsureTrackingEnabled answers with the host's
 * standard 404 before anything else runs, so callers can't learn that tracking exists.
 */
final class TrackingOffTest extends EndpointTestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), PennantServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // Pennant's in-memory store, so an undefined flag is the gate's own error.
        $app['config']->set('pennant.default', 'array');
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * Each way tracking is off for the whole app.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function offStates(): iterable
    {
        yield 'the tracking switch is off' => [['global.tracking_enabled' => false], []];
        yield 'activitylog.enabled is false' => [[], ['activitylog.enabled' => false]];
        yield 'the config is invalid' => [['strict' => 'yes'], []];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $appConfig
     */
    #[DataProvider('offStates')]
    public function test_a_valid_request_gets_the_undefined_route_404_when_tracking_is_off(array $changes, array $appConfig): void
    {
        $this->publishWith($changes);
        config($appConfig);

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
        $this->assertSame([], $this->rows());
        // Off is not an error: nothing is reported (an invalid config logs its one line instead).
        Exceptions::assertNothingReported();
    }

    #[DataProvider('offStates')]
    public function test_an_invalid_or_oversize_payload_gets_the_same_404_when_tracking_is_off(array $changes, array $appConfig): void
    {
        $this->publishWith([...$changes, 'http.max_body_bytes' => 16]);
        config($appConfig);

        $this->assertHidden($this->send('not json'));
        $this->assertHidden($this->sendEnvelope(['event' => 'no.such_event', 'description' => 'x']));
    }

    public function test_spatie_logging_disabled_at_runtime_gets_the_404_and_nothing_is_reported(): void
    {
        activity()->disableLogging();

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
        $this->assertSame([], $this->rows());
        Exceptions::assertNothingReported();
    }

    public function test_the_schema_route_is_absent_while_disabled(): void
    {
        // Off by default, so never registered: whatever is sent, the host's own 404.
        $uri = '/api/tracked_events/schemas';
        config(['event-analytics.http.routes.schemas.token' => 'fixture-schema-token-3c9e']);

        $this->assertHidden($this->call('GET', $uri, [], [], [], [...self::JSON_HEADERS, 'HTTP_X_EVENT_ANALYTICS_TOKEN' => 'fixture-schema-token-3c9e']), $uri, 'GET');
    }

    public function test_a_config_removed_after_boot_gets_the_404(): void
    {
        config(['event-analytics' => null]);

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function strictModes(): iterable
    {
        yield 'non-strict' => [false];
        yield 'strict' => [true];
    }

    #[DataProvider('strictModes')]
    public function test_a_gate_error_gets_the_404_and_is_reported_without_a_key_in_both_modes(bool $strict): void
    {
        // No Pennant flag is defined, so the gate throws on the tracking flag.
        $this->publishWith(['strict' => $strict, 'global.driver' => PennantTrackingGate::class]);

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
        $this->assertReportedOnce('Tracking over HTTP ended Skipped(gate_error), caused by RuntimeException.');
    }

    #[DefineEnvironment('requireAuthAndThrottleOnTheRoute')]
    public function test_the_check_runs_before_the_configured_middleware(): void
    {
        // Signed out, on a route behind `auth`: off, the caller gets the 404, not a 401.
        $this->publishWith([...$this->routeMiddleware(['api', 'auth']), 'global.tracking_enabled' => false]);

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
    }

    #[DefineEnvironment('throttleTheRouteToOneRequest')]
    public function test_no_rate_limit_is_consumed_while_tracking_is_off(): void
    {
        // Both limits allow one request a minute: the route's `throttle` and the package's own.
        $this->publishWith([...$this->routeMiddleware(['api', 'throttle:1,1']), 'http.rate_limit_per_minute' => 1, 'global.tracking_enabled' => false]);
        $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]);
        $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]);

        config(['event-analytics.global.tracking_enabled' => true]);

        $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES])->assertCreated();
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_with_tracking_on_the_request_reaches_the_controller(): void
    {
        $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES])->assertCreated();
    }

    protected function requireAuthAndThrottleOnTheRoute($app): void
    {
        $this->publish([...self::stub(), ...$this->routeMiddlewareConfig(['api', 'auth'])], $app);
    }

    protected function throttleTheRouteToOneRequest($app): void
    {
        $this->publish([...self::stub(), ...$this->routeMiddlewareConfig(['api', 'throttle:1,1'])], $app);
    }

    /**
     * The stub's http section with the tracked-events route's middleware replaced, for publishing
     * before boot (routes are registered then).
     *
     * @param  list<string>  $middleware
     * @return array{http: array<string, mixed>}
     */
    private function routeMiddlewareConfig(array $middleware): array
    {
        $http = self::stub()['http'];
        $http['routes']['tracked_events']['middleware'] = $middleware;

        return ['http' => $http];
    }

    /**
     * The same change as a publishWith() change, so a later publishWith() keeps it.
     *
     * @param  list<string>  $middleware
     * @return array<string, list<string>>
     */
    private function routeMiddleware(array $middleware): array
    {
        return ['http.routes.tracked_events.middleware' => $middleware];
    }
}
