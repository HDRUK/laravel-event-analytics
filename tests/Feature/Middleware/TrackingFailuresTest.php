<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Middleware;

use Closure;
use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Exceptions\UnknownEventException;
use Hdruk\EventAnalytics\Http\Middleware\TrackEvent;
use Hdruk\EventAnalytics\Http\Middleware\TrackRegisteredRoutes;
use Hdruk\EventAnalytics\Tests\Fixtures\Auth\ThrowingUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\ThrowingConfigValidator;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\DatasetsListedSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Tracking failures in the middleware never change the host's response, which has already been
 * sent. In non-strict mode they are reported, never thrown; in strict mode terminate() throws.
 * Extractor output is untrusted: it is sanitised, then validated, and only validated keys are
 * stored.
 */
final class TrackingFailuresTest extends MiddlewareTestCase
{
    private const MESSAGE = 'Tracking "'.self::EVENT.'" ended ';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * Each extractor failure, the reason it is reported with, and what strict mode throws.
     *
     * Built lazily: a ValidationException needs the application, which providers run without.
     *
     * @return iterable<string, array{0: 'properties'|'subject', 1: Closure(): Throwable, 2: string, 3: class-string<Throwable>}>
     */
    public static function extractorFailures(): iterable
    {
        $error = fn (): Throwable => new RuntimeException(self::SENTINEL);
        $invalid = fn (): Throwable => ValidationException::withMessages(['path' => self::SENTINEL]);

        yield 'fromHttp() fails' => ['properties', $error, 'Failed(invalid_properties), caused by '.RuntimeException::class.'.', TrackingFailedException::class];
        yield 'fromHttp() rejects its input' => ['properties', $invalid, 'Failed(invalid_properties), caused by '.ValidationException::class.'.', ValidationException::class];
        yield 'subjectFromHttp() fails' => ['subject', $error, 'Failed(invalid_subject), caused by '.RuntimeException::class.'.', TrackingFailedException::class];
        yield 'subjectFromHttp() finds no record' => ['subject', fn (): Throwable => new ModelNotFoundException, 'Failed(invalid_subject), caused by '.ModelNotFoundException::class.'.', TrackingFailedException::class];
        yield 'subjectFromHttp() rejects its input' => ['subject', $invalid, 'Failed(invalid_subject), caused by '.ValidationException::class.'.', ValidationException::class];
    }

    /**
     * @param  'properties'|'subject'  $extractor
     * @param  Closure(): Throwable  $error
     */
    #[DataProvider('extractorFailures')]
    public function test_an_extractor_failure_is_reported_and_the_response_is_unchanged(string $extractor, Closure $error, string $result, string $thrown): void
    {
        $this->publishWithEvent(['strict' => false]);
        $this->failExtractor($extractor, $error());
        $this->indexRoute();

        $this->getJson(self::URI)->assertOk()->assertExactJson(self::INDEX_BODY);

        $this->assertReportedOnce(self::MESSAGE.$result);
    }

    /**
     * @param  'properties'|'subject'  $extractor
     * @param  Closure(): Throwable  $error
     * @param  class-string<Throwable>  $thrown
     */
    #[DataProvider('extractorFailures')]
    public function test_in_strict_mode_terminate_throws_for_an_extractor_failure_after_the_response(string $extractor, Closure $error, string $result, string $thrown): void
    {
        $this->publishWithEvent(['strict' => true]);
        $this->failExtractor($extractor, $error());
        $request = Request::create(self::URI);
        $response = new JsonResponse(self::INDEX_BODY);
        $middleware = app(TrackEvent::class);

        $this->assertSame($response, $middleware->handle($request, fn (): Response => $response, self::EVENT));
        $this->expectException($thrown);

        $middleware->terminate($request, $response);
    }

    public function test_a_user_resolver_error_is_a_reported_gate_error(): void
    {
        $this->publishWithEvent(['strict' => false, 'http.user_resolver' => ThrowingUserResolver::class]);
        $this->indexRoute();

        $this->getJson(self::URI)->assertOk();

        $this->assertReportedOnce(self::MESSAGE.'Skipped(gate_error), caused by '.RuntimeException::class.'.');
    }

    public function test_an_error_while_validating_for_a_registered_route_is_a_reported_gate_error(): void
    {
        $this->publishWithEvent(['strict' => false]);
        $this->app->instance(ConfigValidator::class, new ThrowingConfigValidator);
        $this->trackRoutesGlobally();
        $this->indexRoute(middleware: []);

        $this->getJson(self::URI)->assertOk()->assertExactJson(self::INDEX_BODY);

        $this->assertReportedOnce('Tracking over HTTP ended Skipped(gate_error), caused by '.LogicException::class.'.');
    }

    public function test_an_error_while_validating_for_a_registered_route_throws_in_strict_mode(): void
    {
        $this->publishWithEvent(['strict' => true]);
        $this->app->instance(ConfigValidator::class, new ThrowingConfigValidator);
        $this->indexRoute(middleware: []);
        $request = Request::create(self::URI);
        $request->setRouteResolver(fn () => Route::getRoutes()->match($request));
        $response = new JsonResponse(self::INDEX_BODY);
        $middleware = app(TrackRegisteredRoutes::class);

        $this->assertSame($response, $middleware->handle($request, fn (): Response => $response));
        $this->expectException(TrackingFailedException::class);

        $middleware->terminate($request, $response);
    }

    public function test_the_user_resolver_is_not_called_while_attribution_is_off(): void
    {
        // Attribution is applied before the causer is looked up, as for server code: a resolver
        // that would fail is never reached, and the row is written with no causer.
        $this->publishWithEvent(['global.attribution_enabled' => false, 'http.user_resolver' => ThrowingUserResolver::class]);
        $this->indexRoute();

        $this->getJson(self::URI)->assertOk();

        $this->assertSame([null, null], [$this->row()->causer_type, $this->row()->causer_id]);
        Exceptions::assertNothingReported();
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, array<string, mixed>>}>
     */
    public static function switchedOff(): iterable
    {
        yield 'tracking off globally' => [['global.tracking_enabled' => false], []];
        yield 'the event off' => [[], [self::EVENT => ['enabled' => false]]];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, array<string, mixed>>  $eventChanges
     */
    #[DataProvider('switchedOff')]
    public function test_while_switched_off_the_extractor_is_never_called_and_nothing_is_reported(array $changes, array $eventChanges): void
    {
        // Strict mode, so anything reported would be thrown instead.
        $this->publishWithEvent(['strict' => true, ...$changes], $eventChanges);
        $this->failExtractor('properties', new RuntimeException('The extractor ran.'));
        $this->failExtractor('subject', new RuntimeException('The extractor ran.'));
        $this->indexRoute();
        $this->trackRoutesGlobally();

        $this->getJson(self::URI)->assertOk();

        $this->assertSame(0, DatasetsListedSchema::$extractions);
        $this->assertNothingHappened();
    }

    public function test_track_event_with_an_unregistered_key_is_a_reported_unknown_event(): void
    {
        $this->publishWithEvent(['strict' => false]);
        $this->indexRoute(['track-event:datasets.never_registered']);

        $this->getJson(self::URI)->assertOk();

        $this->assertReportedOnce('Tracking "datasets.never_registered" ended Failed(unknown_event), caused by '.UnknownEventException::class.'.');
    }

    public function test_track_event_with_an_unregistered_key_throws_in_strict_mode(): void
    {
        $this->publishWithEvent(['strict' => true]);
        $this->indexRoute(['track-event:datasets.never_registered']);

        $this->expectException(UnknownEventException::class);

        $this->getJson(self::URI);
    }

    public function test_an_unregistered_key_does_not_stop_the_other_keys_of_the_route(): void
    {
        $this->publishWithEvent(['strict' => false]);
        $this->indexRoute(['track-event:datasets.never_registered,'.self::EVENT]);

        $this->getJson(self::URI)->assertOk();

        // One report for the unregistered key, and the registered one still written.
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->key === 'datasets.never_registered');
        $this->assertSame(['listed'], array_map(fn (stdClass $row): string => $row->event, $this->rows()));
    }

    public function test_track_event_without_a_key_writes_and_logs_nothing_as_a_setup_error(): void
    {
        $this->publishWithEvent(['strict' => false]);
        $this->indexRoute(['track-event']);

        $this->getJson(self::URI)->assertOk()->assertExactJson(self::INDEX_BODY);

        $this->assertNothingHappened();
    }

    public function test_track_event_without_a_key_throws_in_strict_mode_whatever_the_switches_say(): void
    {
        $this->publishWithEvent(['strict' => true, 'global.tracking_enabled' => false]);
        $this->indexRoute(['track-event']);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('The track-event middleware needs at least one event key: track-event:{key}.');

        $this->getJson(self::URI);
    }

    public function test_track_event_with_an_unregistered_key_reports_nothing_while_tracking_is_off(): void
    {
        $this->publishWithEvent(['strict' => true, 'global.tracking_enabled' => false]);
        $this->indexRoute(['track-event:datasets.never_registered']);

        $this->getJson(self::URI)->assertOk();

        $this->assertNothingHappened();
    }

    public function test_an_invalid_config_writes_nothing_and_logs_only_its_one_line_on_a_tracked_route(): void
    {
        $this->publishWithEvent(['strict' => false, 'max_properties_bytes' => 0]);
        $this->trackRoutesGlobally();
        $this->indexRoute([]);

        $this->getJson(self::URI)->assertOk();

        $this->assertSame([], $this->rows());
        $this->assertCount(1, $this->logged);
        $this->assertSame('error', $this->logged[0]['level']);
        $this->assertStringContainsString('max_properties_bytes', $this->logged[0]['message']);
    }

    public function test_an_invalid_config_throws_from_terminate_on_a_tracked_route_in_strict_mode(): void
    {
        $this->publishWithEvent(['strict' => true, 'max_properties_bytes' => 0]);
        $this->trackRoutesGlobally();
        $this->indexRoute([]);

        $this->expectException(InvalidConfigException::class);

        $this->getJson(self::URI);
    }

    public function test_an_invalid_config_is_never_validated_on_an_untracked_route(): void
    {
        $this->publishWithEvent(['strict' => true, 'max_properties_bytes' => 0]);
        $this->trackRoutesGlobally();
        $this->indexRoute([], name: 'datasets.untracked');

        $this->getJson(self::URI)->assertOk();

        $this->assertNothingHappened();
    }

    public function test_with_no_published_config_every_route_is_untracked(): void
    {
        config(['event-analytics' => null]);
        $this->trackRoutesGlobally();
        $this->indexRoute([]);

        $this->getJson(self::URI)->assertOk();

        $this->assertNothingHappened();
    }

    public function test_control_and_bidi_characters_in_a_query_value_are_removed_before_validation(): void
    {
        DatasetsListedSchema::$fromHttp = fn ($ctx) => ['term' => $ctx->query('term')];
        $this->indexRoute();

        $this->getJson(self::URI.'?term='.rawurlencode("gen\u{202E}om\x07ics"))->assertOk();

        $this->assertSame(['term' => 'genomics'], $this->storedProperties());
    }

    public function test_a_path_to_another_host_from_the_request_is_rejected(): void
    {
        $this->publishWithEvent(['strict' => false]);
        DatasetsListedSchema::$fromHttp = fn ($ctx) => ['path' => $ctx->query('next')];
        $this->indexRoute();

        $this->getJson(self::URI.'?next='.rawurlencode('//evil.example.org'))->assertOk();

        $this->assertReportedOnce(self::MESSAGE.'Failed(invalid_properties), caused by '.ValidationException::class.'.');
    }

    public function test_an_oversize_response_derived_list_is_rejected(): void
    {
        $this->publishWithEvent(['strict' => false]);
        $this->indexRoute(action: fn () => response()->json(self::manyIds()));

        $this->getJson(self::URI)->assertOk();

        $this->assertReportedOnce(self::MESSAGE.'Failed(invalid_properties), caused by '.ValidationException::class.'.');
    }

    public function test_keys_without_a_rule_are_not_stored(): void
    {
        $extracted = [];
        DatasetsListedSchema::$fromHttp = function ($ctx) use (&$extracted): array {
            return $extracted = [
                'filter_keys' => [],
                'password' => $ctx->input('password'),
                'body' => $ctx->responseJson(),
            ];
        };
        Route::post(self::URI, fn () => response()->json(self::INDEX_BODY))->middleware(self::TRACK_EVENT);

        $this->postJson(self::URI, ['password' => self::SENTINEL])->assertOk();

        // The extractor returned both, and neither has a rule.
        $this->assertSame([self::SENTINEL, self::INDEX_BODY], [$extracted['password'], $extracted['body']]);
        $this->assertSame(['filter_keys' => []], $this->storedProperties());
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_a_per_event_max_properties_bytes_admits_a_long_list(): void
    {
        $this->publishWithEvent([], [self::EVENT => ['max_properties_bytes' => 10000]]);
        $this->indexRoute(action: fn () => response()->json(self::manyIds()));

        $this->getJson(self::URI)->assertOk();

        $this->assertCount(500, $this->storedProperties()['result_ids']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Makes one of the event schema's extractors throw.
     *
     * @param  'properties'|'subject'  $extractor
     */
    private function failExtractor(string $extractor, Throwable $error): void
    {
        $fail = fn () => throw $error;

        if ($extractor === 'properties') {
            DatasetsListedSchema::$fromHttp = $fail;

            return;
        }

        DatasetsListedSchema::$subjectFromHttp = $fail;
    }

    /**
     * An index page of 500 six-digit IDs: within the schema's rules, over the default 2,000 bytes.
     *
     * @return array{data: list<array{id: int}>}
     */
    private static function manyIds(): array
    {
        return ['data' => array_map(fn (int $id): array => ['id' => $id], range(100000, 100499))];
    }
}
