<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Middleware;

use Closure;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Http\Middleware\TrackRegisteredRoutes;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\TrackingTestCase;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\DatasetsListedSchema;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/**
 * For tests of the `track-event:` and TrackRegisteredRoutes middleware. The config is published
 * before boot, so the provider registers the `track-event` alias, with one event whose schema
 * reads the request and the response: an index route's returned IDs and filter keys.
 *
 * Requests go through the HTTP kernel, which runs each middleware's terminate() after the
 * response, as a server does once it has sent it.
 */
#[DefineEnvironment('publishWithTheListedEvent')]
abstract class MiddlewareTestCase extends TrackingTestCase
{
    protected const EVENT = 'datasets.listed';

    /** The route name the event's `routes` lists, for TrackRegisteredRoutes. */
    protected const ROUTE = 'datasets.index';

    protected const URI = '/datasets';

    protected const TRACK_EVENT = 'track-event:'.self::EVENT;

    /** What the index route answers, and the default extractor reads. */
    protected const INDEX_BODY = ['data' => [['id' => 3], ['id' => 7]], 'meta' => ['total' => 40]];

    /** The properties the default extractor gives for INDEX_BODY, with no query string. */
    protected const INDEX_PROPERTIES = ['filter_keys' => [], 'result_ids' => [3, 7], 'result_total' => 40];

    private const EVENT_ENTRY = ['schema' => DatasetsListedSchema::class, 'routes' => [self::ROUTE]];

    protected function setUp(): void
    {
        parent::setUp();

        DatasetsListedSchema::reset();
        Exceptions::fake();
    }

    protected function publishWithTheListedEvent($app): void
    {
        $config = self::stub();
        $config['events'][self::EVENT] = self::EVENT_ENTRY;

        $this->publish($config, $app);
    }

    /**
     * Republishes the stub with the listed event, then these changes.
     *
     * @param  array<string, mixed>  $changes  dot-notation key => value
     * @param  array<string, array<string, mixed>>  $eventChanges  event key => field => value
     */
    protected function publishWithEvent(array $changes = [], array $eventChanges = []): void
    {
        $events = [self::EVENT => self::EVENT_ENTRY];
        foreach ($eventChanges as $event => $fields) {
            $events[$event] = [...$events[$event] ?? [], ...$fields];
        }

        $this->publishWith($changes, $events);
    }

    /**
     * A GET route at $uri, named $name unless null, answering with INDEX_BODY unless given an
     * action.
     *
     * @param  list<string>  $middleware
     */
    protected function indexRoute(array $middleware = [self::TRACK_EVENT], ?Closure $action = null, string $uri = self::URI, ?string $name = self::ROUTE): void
    {
        $route = Route::get($uri, $action ?? fn () => response()->json(self::INDEX_BODY))->middleware($middleware);

        if ($name !== null) {
            $route->name($name);
        }
    }

    /**
     * Adds TrackRegisteredRoutes to the global middleware, as a host does.
     */
    protected function trackRoutesGlobally(): void
    {
        $this->app->make(Kernel::class)->pushMiddleware(TrackRegisteredRoutes::class);
    }

    /**
     * Asserts nothing was written, reported or logged.
     */
    protected function assertNothingHappened(): void
    {
        $this->assertSame([], $this->rows());
        $this->assertSame([], $this->logged);
        Exceptions::assertNothingReported();
    }

    /**
     * Asserts one TrackingFailedException was reported, with this message, and nothing written.
     */
    protected function assertReportedOnce(string $message): void
    {
        $this->assertSame([], $this->rows());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === $message && $e->getPrevious() === null);
    }

    /**
     * The one row's properties, decoded, with their keys sorted: the order is the validator's.
     *
     * @return array<array-key, mixed>
     */
    protected function storedProperties(): array
    {
        $properties = json_decode((string) $this->row()->properties, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($properties);
        ksort($properties);

        return $properties;
    }
}
