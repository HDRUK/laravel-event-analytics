<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Integration;

use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Facades\EventAnalytics;
use Hdruk\EventAnalytics\Tests\Feature\Middleware\MiddlewareTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A failing writer (the activity_log table dropped) through every entry point and write mode, as
 * production runs (strict mode off): the host's response is the one it gives with a working
 * writer, except the endpoint's documented 404 for a sync write, and the failure is reported once.
 *
 * Each request is sent twice, with a working writer and then a failing one, and the two responses
 * compared, so the test needs no knowledge of what each entry point answers. Deferred writes run
 * when the test request ends, and queued jobs on the sync connection, inside the call.
 */
final class FailingWriterTest extends MiddlewareTestCase
{
    /** A host route that calls the service, as a product's controller does. */
    private const SERVICE_URI = '/host/pages';

    private const SERVICE_BODY = ['saved' => true];

    private const ENDPOINT_URI = '/api/tracked_events';

    /** An interaction event in the stub, for the service and the endpoint. */
    private const INTERACTION_EVENT = 'pages.viewed';

    private const INTERACTION_PROPERTIES = ['path' => '/datasets'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // As in production: with debug on, Laravel adds the exception to error responses.
        $app['config']->set('app.debug', false);
    }

    /**
     * @return iterable<string, array{string, WriteMode}>
     */
    public static function entryPointsAndModes(): iterable
    {
        foreach (['service', 'endpoint', 'track-event', 'TrackRegisteredRoutes'] as $entryPoint) {
            foreach (WriteMode::cases() as $mode) {
                yield "$entryPoint, {$mode->value}" => [$entryPoint, $mode];
            }
        }
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    #[DataProvider('entryPointsAndModes')]
    public function test_a_failing_writer_never_changes_the_host_response(string $entryPoint, WriteMode $mode): void
    {
        $this->publishWithEvent(['strict' => false, 'write_mode' => $mode]);
        $this->hostRoutes();

        $working = $this->send($entryPoint);
        $this->assertCount(1, $this->rows(), 'The working writer wrote no row.');
        Schema::drop('activity_log');
        $failing = $this->send($entryPoint);

        $expected = $entryPoint === 'endpoint' && $mode === WriteMode::Sync ? $this->undefinedRouteResponse() : $working;
        $this->assertSame(
            [$expected->getStatusCode(), $expected->headers->get('Content-Type'), $expected->getContent()],
            [$failing->getStatusCode(), $failing->headers->get('Content-Type'), $failing->getContent()],
        );
        $event = in_array($entryPoint, ['service', 'endpoint'], true) ? self::INTERACTION_EVENT : self::EVENT;
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === "Tracking \"$event\" ended Failed(write_error), caused by ".QueryException::class.'.');
    }

    /**
     * The service route, and the index route tracked by `track-event:` or, globally added, by
     * TrackRegisteredRoutes (the event's `routes` lists the index route's name).
     */
    private function hostRoutes(): void
    {
        Route::post(self::SERVICE_URI, function (): array {
            EventAnalytics::track(self::INTERACTION_EVENT, self::INTERACTION_PROPERTIES);

            return self::SERVICE_BODY;
        });
        Route::get('/tracked-by-track-event', fn () => response()->json(self::INDEX_BODY))->middleware(self::TRACK_EVENT);
        $this->indexRoute([]);
    }

    private function send(string $entryPoint): TestResponse
    {
        if ($entryPoint === 'TrackRegisteredRoutes') {
            $this->trackRoutesGlobally();
        }

        return match ($entryPoint) {
            'service' => $this->postJson(self::SERVICE_URI),
            'endpoint' => $this->postJson(self::ENDPOINT_URI, ['event' => self::INTERACTION_EVENT, 'properties' => self::INTERACTION_PROPERTIES]),
            'track-event' => $this->getJson('/tracked-by-track-event'),
            'TrackRegisteredRoutes' => $this->getJson(self::URI),
        };
    }

    /**
     * What an undefined route at the endpoint's path answers: the endpoint's documented 404.
     */
    private function undefinedRouteResponse(): TestResponse
    {
        $response = $this->postJson('/api/no_such_route', []);
        $response->setContent(str_replace('api/no_such_route', ltrim(self::ENDPOINT_URI, '/'), $response->getContent() ?: ''));

        return $response;
    }
}
