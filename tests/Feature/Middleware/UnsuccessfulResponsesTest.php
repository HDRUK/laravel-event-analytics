<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Middleware;

use Closure;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\DatasetsListedSchema;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Both middleware track only successful (2xx) and redirect (3xx) responses. For any other, the
 * route's action didn't happen, so terminate() returns before doing anything: no extraction,
 * no validation, no write, and nothing reported or logged, because it isn't an error.
 */
final class UnsuccessfulResponsesTest extends MiddlewareTestCase
{
    private const TRACK_EVENT_KIND = 'track-event:';

    private const ROUTES_KIND = 'TrackRegisteredRoutes';

    protected function setUp(): void
    {
        parent::setUp();

        // An extractor that is never called while the response is unsuccessful.
        DatasetsListedSchema::$fromHttp = fn () => throw new RuntimeException('The extractor ran.');
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function unsuccessfulResponses(): iterable
    {
        foreach ([self::TRACK_EVENT_KIND, self::ROUTES_KIND] as $kind) {
            foreach ([400, 401, 403, 404, 422, 429, 500] as $status) {
                yield "$kind $status" => [$kind, $status];
            }
        }
    }

    #[DataProvider('unsuccessfulResponses')]
    public function test_an_unsuccessful_response_is_not_tracked_and_nothing_is_reported_or_logged(string $kind, int $status): void
    {
        $this->routeFor($kind, fn () => response()->json(['message' => 'Refused.'], $status));

        $this->getJson(self::URI)->assertStatus($status);

        $this->assertSame(0, DatasetsListedSchema::$extractions);
        $this->assertNothingHappened();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function kinds(): iterable
    {
        yield self::TRACK_EVENT_KIND => [self::TRACK_EVENT_KIND];
        yield self::ROUTES_KIND => [self::ROUTES_KIND];
    }

    #[DataProvider('kinds')]
    public function test_a_500_from_an_exception_in_the_controller_is_not_tracked(string $kind): void
    {
        $this->routeFor($kind, fn () => throw new RuntimeException('The controller failed.'));

        $this->getJson(self::URI)->assertInternalServerError();

        // Only the host's own exception is reported.
        $this->assertSame([0, []], [DatasetsListedSchema::$extractions, $this->rows()]);
        Exceptions::assertReported(RuntimeException::class);
        Exceptions::assertNotReported(TrackingFailedException::class);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function successfulResponses(): iterable
    {
        foreach ([self::TRACK_EVENT_KIND, self::ROUTES_KIND] as $kind) {
            foreach ([200, 201, 204, 301, 302, 304] as $status) {
                yield "$kind $status" => [$kind, $status];
            }
        }
    }

    #[DataProvider('successfulResponses')]
    public function test_a_successful_or_redirect_response_is_tracked(string $kind, int $status): void
    {
        DatasetsListedSchema::$fromHttp = null;
        $this->routeFor($kind, fn () => response('', $status, $status >= 300 && $status < 304 ? ['Location' => '/elsewhere'] : []));

        $this->get(self::URI)->assertStatus($status);

        $this->assertSame(['filter_keys' => [], 'result_ids' => [], 'result_total' => null], $this->storedProperties());
    }

    /**
     * The index route, tracked by `track-event:` or, for TrackRegisteredRoutes, by its name.
     */
    private function routeFor(string $kind, Closure $action): void
    {
        if ($kind === self::ROUTES_KIND) {
            $this->trackRoutesGlobally();
            $this->indexRoute([], $action);

            return;
        }

        $this->indexRoute([self::TRACK_EVENT], $action);
    }
}
