<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Middleware;

use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Http\Middleware\TrackEvent;
use Hdruk\EventAnalytics\Http\Middleware\TrackRegisteredRoutes;
use Hdruk\EventAnalytics\Jobs\WriteTrackedEvent;
use Hdruk\EventAnalytics\Schemas\EmptySchema;
use Hdruk\EventAnalytics\Tests\Fixtures\Auth\RequestAttributeUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CountingConfigValidator;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\DatasetsListedSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Both middleware track after the response has been sent: handle() only passes the request on
 * and records the time, and terminate() does the rest, whatever the write mode.
 */
final class AfterResponseTest extends MiddlewareTestCase
{
    private const TRACK_SEARCHED = 'track-event:datasets.searched';

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_handle_does_no_lookup_extraction_validation_gate_check_or_write(): void
    {
        $this->app->instance(ConfigValidator::class, $validator = new CountingConfigValidator);
        $spies = $this->spyOnTheDrivers();
        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });

        $request = $this->indexRequest();
        $response = new JsonResponse(self::INDEX_BODY);
        $returnedByTrackEvent = app(TrackEvent::class)->handle($request, fn (): Response => $response, self::EVENT);
        $returnedByTrackRegisteredRoutes = app(TrackRegisteredRoutes::class)->handle($request, fn (): Response => $response);

        // Both pass the response on unchanged.
        $this->assertSame([$response, $response], [$returnedByTrackEvent, $returnedByTrackRegisteredRoutes]);
        $this->assertSame([0, 0, 0], [$validator->fullValidations, DatasetsListedSchema::$extractions, $queryCount]);
        $spies['gate']->shouldNotHaveReceived('trackingEnabled');
        $spies['settings']->shouldNotHaveReceived('get');
        $spies['sanitiser']->shouldNotHaveReceived('sanitise');
        $spies['resolver']->shouldNotHaveReceived('user');
        $this->assertSame([], $this->rows());
    }

    /**
     * @return iterable<string, array{0: WriteMode}>
     */
    public static function directWriteModes(): iterable
    {
        yield 'sync' => [WriteMode::Sync];
        yield 'defer' => [WriteMode::Defer];
    }

    #[DataProvider('directWriteModes')]
    public function test_a_sync_or_defer_row_is_written_in_terminate_not_in_handle(WriteMode $mode): void
    {
        $this->publishWithEvent(['write_mode' => $mode]);
        [$middleware, $request, $response] = $this->handled();
        $this->assertSame([], $this->rows());

        $middleware->terminate($request, $response);

        // Written there and then: the response has gone, so nothing is left for later.
        $this->assertCount(1, $this->rows());
        $this->assertSame(0, $this->app->make(DeferredCallbackCollection::class)->count());
    }

    public function test_a_queued_event_is_dispatched_in_terminate_with_no_request_or_response(): void
    {
        Queue::fake();
        $this->publishWithEvent(['write_mode' => WriteMode::Queue]);
        [$middleware, $request, $response] = $this->handled();
        Queue::assertNothingPushed();

        $middleware->terminate($request, $response);

        Queue::assertPushed(WriteTrackedEvent::class, function (WriteTrackedEvent $job): bool {
            $serialised = serialize($job);

            return ! str_contains($serialised, Request::class) && ! str_contains($serialised, 'HttpFoundation');
        });
    }

    public function test_created_at_is_the_time_handle_ran_not_the_time_terminate_ran(): void
    {
        $this->freezeSecond();
        $servedAt = CarbonImmutable::now();
        [$middleware, $request, $response] = $this->handled();

        $this->travel(10)->minutes();
        $middleware->terminate($request, $response);

        $this->assertSame($servedAt->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'), $this->row()->created_at);
    }

    public function test_a_sync_row_is_not_rolled_back_with_a_transaction_the_controller_rolled_back(): void
    {
        $this->indexRoute(action: function () {
            DB::beginTransaction();
            Dataset::create();
            DB::rollBack();

            return response()->json(self::INDEX_BODY);
        });

        $this->get(self::URI)->assertOk();

        $this->assertSame(0, Dataset::query()->count());
        $this->assertCount(1, $this->rows());
    }

    public function test_terminate_tracks_nothing_when_handle_never_ran(): void
    {
        // As when an earlier middleware answered first: the route's action never ran.
        app(TrackEvent::class)->terminate($this->indexRequest(), new JsonResponse(self::INDEX_BODY));

        $this->assertNothingHappened();
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_track_event_writes_the_returned_ids_and_the_query_filters(): void
    {
        $this->indexRoute();

        $this->getJson(self::URI.'?filter[licence]=open&filter[topic]=genomics')->assertOk()->assertExactJson(self::INDEX_BODY);

        $this->assertSame([...self::INDEX_PROPERTIES, 'filter_keys' => ['licence', 'topic']], $this->storedProperties());
        $this->assertSame(['datasets', 'listed', 'dataset_listed'], [$this->row()->log_name, $this->row()->event, $this->row()->description]);
    }

    public function test_the_subject_comes_from_the_route_bound_model(): void
    {
        $dataset = Dataset::create();
        DatasetsListedSchema::$subjectFromHttp = fn ($ctx) => $ctx->route('dataset');
        $this->indexRoute(['api', self::TRACK_EVENT], fn (Dataset $dataset) => response()->json(self::INDEX_BODY), '/datasets/{dataset}');

        $this->getJson("/datasets/{$dataset->getKey()}")->assertOk();

        $this->assertSame([Dataset::class, $dataset->getKey()], [$this->row()->subject_type, $this->row()->subject_id]);
    }

    public function test_the_causer_is_the_user_the_resolver_finds_for_the_request_the_middleware_handled(): void
    {
        // The request the middleware saw, not whatever request the container holds.
        $this->publishWithEvent(['http.user_resolver' => RequestAttributeUserResolver::class]);
        $user = User::create();
        $request = $this->indexRequest();
        $request->attributes->set(RequestAttributeUserResolver::ATTRIBUTE, $user);
        $response = new JsonResponse(self::INDEX_BODY);
        $middleware = app(TrackEvent::class);

        $middleware->handle($request, fn (): Response => $response, self::EVENT);
        $middleware->terminate($request, $response);

        $this->assertSame([User::class, $user->getKey()], [$this->row()->causer_type, $this->row()->causer_id]);
    }

    public function test_a_route_with_two_track_event_entries_tracks_each_once(): void
    {
        $this->publishWithTheSearchedEvent();
        $this->indexRoute([self::TRACK_EVENT, self::TRACK_SEARCHED]);

        $this->getJson(self::URI)->assertOk();

        $this->assertSame(['listed', 'searched'], $this->trackedEvents());
    }

    public function test_an_event_whose_schema_has_no_extractors_is_tracked_with_no_properties_or_subject(): void
    {
        // The defaults of Schema::fromHttp() and subjectFromHttp(), as for the shipped EmptySchema.
        $this->publishWithEvent([], [self::EVENT => ['schema' => EmptySchema::class]]);
        $this->indexRoute();

        $this->getJson(self::URI)->assertOk();

        $this->assertSame([], $this->storedProperties());
        $this->assertSame([null, null], [$this->row()->subject_type, $this->row()->subject_id]);
    }

    public function test_one_entry_with_several_keys_tracks_each_in_order(): void
    {
        $this->publishWithTheSearchedEvent();
        $this->indexRoute(['track-event:datasets.listed,datasets.searched']);

        $this->getJson(self::URI)->assertOk();

        $this->assertSame(['listed', 'searched'], $this->trackedEvents());
    }

    public function test_a_group_entry_and_a_route_entry_track_the_events_of_both(): void
    {
        $this->publishWithTheSearchedEvent();
        Route::middleware(self::TRACK_EVENT)->group(fn () => $this->indexRoute([self::TRACK_SEARCHED]));

        $this->getJson(self::URI)->assertOk();

        $this->assertSame(['listed', 'searched'], $this->trackedEvents());
    }

    /**
     * The route group's middleware, then the route's own.
     *
     * @return iterable<string, array{0: list<string>, 1: list<string>}>
     */
    public static function repeatedKeys(): iterable
    {
        yield 'twice in one entry' => [[], ['track-event:datasets.listed,datasets.listed,datasets.searched']];
        yield 'in two entries' => [[], [self::TRACK_EVENT, 'track-event:datasets.listed,datasets.searched']];
        yield 'in a group and a route' => [[self::TRACK_EVENT], ['track-event:datasets.searched,datasets.listed']];
    }

    /**
     * @param  list<string>  $groupMiddleware
     * @param  list<string>  $routeMiddleware
     */
    #[DataProvider('repeatedKeys')]
    public function test_a_key_listed_more_than_once_is_tracked_once(array $groupMiddleware, array $routeMiddleware): void
    {
        $this->publishWithTheSearchedEvent();
        Route::middleware($groupMiddleware)->group(fn () => $this->indexRoute($routeMiddleware));

        $this->getJson(self::URI)->assertOk();

        $this->assertEqualsCanonicalizing(['listed', 'searched'], $this->trackedEvents());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Publishes a second event, `datasets.searched`, with the listed event's schema.
     */
    private function publishWithTheSearchedEvent(): void
    {
        $this->publishWithEvent([], ['datasets.searched' => ['schema' => DatasetsListedSchema::class]]);
    }

    /**
     * Each row's event, in the order written.
     *
     * @return list<string>
     */
    private function trackedEvents(): array
    {
        return array_map(fn (stdClass $row): string => $row->event, $this->rows());
    }

    /**
     * The `track-event:` middleware after handle() has run for an index request.
     *
     * @return array{0: TrackEvent, 1: Request, 2: JsonResponse}
     */
    private function handled(): array
    {
        $request = $this->indexRequest();
        $response = new JsonResponse(self::INDEX_BODY);
        $middleware = app(TrackEvent::class);
        $middleware->handle($request, fn (): Response => $response, self::EVENT);

        return [$middleware, $request, $response];
    }

    private function indexRequest(): Request
    {
        return Request::create(self::URI);
    }

    /**
     * Spies in place of every driver a tracking call uses.
     *
     * @return array{gate: MockInterface, settings: MockInterface, sanitiser: MockInterface, resolver: MockInterface}
     */
    private function spyOnTheDrivers(): array
    {
        $spies = [
            'gate' => Mockery::spy(TrackingGate::class),
            'settings' => Mockery::spy(EventSettingsRepository::class),
            'sanitiser' => Mockery::spy(SanitisesInput::class),
            'resolver' => Mockery::spy(ResolvesTrackingUser::class),
        ];
        $this->app->instance(TrackingGate::class, $spies['gate']);
        $this->app->instance(EventSettingsRepository::class, $spies['settings']);
        $this->app->instance(SanitisesInput::class, $spies['sanitiser']);
        $this->app->instance(ResolvesTrackingUser::class, $spies['resolver']);

        return $spies;
    }
}
