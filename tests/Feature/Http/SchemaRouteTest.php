<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Gates\PennantTrackingGate;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\PennantServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;

/**
 * `GET api/tracked_events/schemas`: the enabled interaction events' schemas, for front-end
 * servers holding the configured token. To anyone else, and while tracking is off, the route
 * looks absent.
 */
final class SchemaRouteTest extends EndpointTestCase
{
    private const SCHEMAS_URI = '/api/tracked_events/schemas';

    private const TOKEN = 'fixture-schema-token-3c9e';

    /** The token header, as a server variable. */
    private const TOKEN_HEADER = 'HTTP_X_EVENT_ANALYTICS_TOKEN';

    /** The config changes that switch the route on with TOKEN. */
    private const ROUTE_ON = ['http.routes.schemas.enabled' => true, 'http.routes.schemas.token' => self::TOKEN];

    /** The stub's interaction events that are enabled, in config order. */
    private const STUB_EVENTS = ['pages.viewed', 'clicks.clicked_referral_link'];

    private const SETTINGS_MIGRATION = __DIR__.'/../../../database/migrations/create_tracked_event_settings_table.php.stub';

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

    /**
     * The stub with the schema route on, published before boot so the route is registered.
     */
    protected function publishTheStub($app): void
    {
        $this->publish(self::configWith(self::ROUTE_ON), $app);
    }

    protected function requireAuthOnTheSchemaRoute($app): void
    {
        $this->publish(self::configWith([...self::ROUTE_ON, 'http.routes.schemas.middleware' => ['api', 'auth']]), $app);
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $appConfig
     */
    #[DataProviderExternal(TrackingOffTest::class, 'offStates')]
    public function test_the_route_gets_the_undefined_route_404_when_tracking_is_off(array $changes, array $appConfig): void
    {
        $this->publishWithRoute($changes);
        config($appConfig);

        $this->assertSchemasHidden($this->fetchSchemas(self::TOKEN));
        Exceptions::assertNothingReported();
    }

    public function test_spatie_logging_disabled_at_runtime_gets_the_404(): void
    {
        activity()->disableLogging();

        $this->assertSchemasHidden($this->fetchSchemas(self::TOKEN));
        Exceptions::assertNothingReported();
    }

    #[DataProviderExternal(TrackingOffTest::class, 'strictModes')]
    public function test_a_gate_error_gets_the_404_and_is_reported(bool $strict): void
    {
        // No Pennant flag is defined, so the gate throws on the tracking flag.
        $this->publishWithRoute(['strict' => $strict, 'global.driver' => PennantTrackingGate::class]);

        $this->assertSchemasHidden($this->fetchSchemas(self::TOKEN));
        $this->assertReportedOnce('Tracking over HTTP ended Skipped(gate_error), caused by RuntimeException.');
    }

    #[DataProviderExternal(TrackingOffTest::class, 'strictModes')]
    public function test_a_settings_driver_error_gets_the_404_and_is_reported(bool $strict): void
    {
        // No tracked_event_settings table exists, so the first event's lookup fails.
        $this->publishWithRoute(['strict' => $strict, 'settings.driver' => DatabaseEventSettingsRepository::class]);

        $this->assertSchemasHidden($this->fetchSchemas(self::TOKEN));
        $this->assertReportedOnce('Tracking "pages.viewed" ended Skipped(gate_error), caused by '.QueryException::class.'.');
    }

    /**
     * @return iterable<string, array{0: string|null, 1: string|null}>
     */
    public static function rejectedTokens(): iterable
    {
        yield 'no token configured' => [null, self::TOKEN];
        yield 'an empty token configured, sent empty' => ['', ''];
        yield 'an empty token configured, not sent' => ['', null];
        yield 'no header' => [self::TOKEN, null];
        yield 'an empty header' => [self::TOKEN, ''];
        yield 'a wrong token' => [self::TOKEN, 'wrong-token'];
        yield 'the token in upper case' => [self::TOKEN, strtoupper(self::TOKEN)];
        yield 'the token with a scheme' => [self::TOKEN, 'Bearer '.self::TOKEN];
        yield 'the token cut short' => [self::TOKEN, substr(self::TOKEN, 0, -1)];
    }

    #[DataProvider('rejectedTokens')]
    public function test_a_missing_or_wrong_token_gets_the_404_and_nothing_is_reported(?string $configured, ?string $sent): void
    {
        $this->publishWithRoute(['http.routes.schemas.token' => $configured]);

        $this->assertSchemasHidden($this->fetchSchemas($sent));
        Exceptions::assertNothingReported();
    }

    public function test_the_token_is_checked_before_any_event_is_read(): void
    {
        // With the wrong token, a broken settings driver is never reached: nothing is reported.
        $this->publishWithRoute(['settings.driver' => DatabaseEventSettingsRepository::class]);

        $this->assertSchemasHidden($this->fetchSchemas('wrong-token'));
        Exceptions::assertNothingReported();
    }

    #[DefineEnvironment('requireAuthOnTheSchemaRoute')]
    public function test_the_token_is_checked_before_the_configured_middleware(): void
    {
        // Signed out, on a route behind `auth`: without the token, the 404, not auth's 401.
        $this->publishWithRoute(['http.routes.schemas.middleware' => ['api', 'auth']]);

        $this->assertSchemasHidden($this->fetchSchemas(null));
        $this->fetchSchemas(self::TOKEN)->assertUnauthorized();
    }

    public function test_the_token_is_read_from_the_config_not_the_environment(): void
    {
        // As after config:cache, when env() no longer reads .env: only the config's value counts.
        $this->publishWithRoute();
        $_SERVER['EVENT_ANALYTICS_SCHEMA_TOKEN'] = $_ENV['EVENT_ANALYTICS_SCHEMA_TOKEN'] = 'environment-token';

        try {
            $this->assertSchemasHidden($this->fetchSchemas('environment-token'));
            $this->fetchSchemas(self::TOKEN)->assertOk();
        } finally {
            unset($_SERVER['EVENT_ANALYTICS_SCHEMA_TOKEN'], $_ENV['EVENT_ANALYTICS_SCHEMA_TOKEN']);
        }
    }

    public function test_server_events_are_never_listed(): void
    {
        $this->publishWithRoute([], ['users.created' => ['enabled' => true]]);

        $events = $this->eventKeys($this->fetchSchemas(self::TOKEN));

        $this->assertNotContains('users.created', $events);
        $this->assertNotContains('enquiries.submitted', $events);
    }

    public function test_events_disabled_in_the_config_are_not_listed(): void
    {
        $this->publishWithRoute([], ['pages.viewed' => ['enabled' => false]]);

        $this->assertSame(['clicks.clicked_referral_link'], $this->eventKeys($this->fetchSchemas(self::TOKEN)));
    }

    public function test_the_settings_override_decides_which_events_are_listed(): void
    {
        $this->withDatabaseSettings();
        $settings = app(EventSettingsRepository::class);
        $settings->set('pages.viewed', false, null);
        $settings->set('forms.submitted', true, null);

        $this->assertSame(['clicks.clicked_referral_link', 'forms.submitted'], $this->eventKeys($this->fetchSchemas(self::TOKEN)));
    }

    public function test_no_enabled_interaction_events_gives_200_with_an_empty_events_object(): void
    {
        $this->publishWithRoute([], array_fill_keys(self::STUB_EVENTS, ['enabled' => false]));

        $response = $this->fetchSchemas(self::TOKEN);

        // The version is the SHA-256 of "{}": events is an object even when empty.
        $response->assertOk();
        $this->assertSame('{"version":"44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a","events":{}}', $response->getContent());
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_enabled_interaction_events_are_listed_in_config_order(): void
    {
        $response = $this->fetchSchemas(self::TOKEN);

        $response->assertOk();
        $this->assertSame(['version', 'events'], array_keys($response->json()));
        $this->assertSame(self::STUB_EVENTS, $this->eventKeys($response));
    }

    public function test_the_export_command_prints_exactly_the_route_body(): void
    {
        $body = $this->fetchSchemas(self::TOKEN)->getContent();

        Artisan::call('event-analytics:export');

        $this->assertSame($body."\n", Artisan::output());
    }

    public function test_each_event_lists_its_names_auth_subject_types_and_json_schema(): void
    {
        $this->publishWithRoute();

        $this->assertSame([
            'log_name' => 'pages',
            'event' => 'viewed',
            'requires_auth' => false,
            'subject_types' => [],
            'properties' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'path' => ['type' => 'string', 'maxLength' => 2048, 'pattern' => "^/(?!/)[A-Za-z0-9\\-._~!$&'()*+,;=:@%/]*$"],
                ],
                'required' => ['path'],
            ],
        ], $this->fetchSchemas(self::TOKEN)->json('events')['pages.viewed']);
    }

    public function test_subject_types_are_listed_by_their_backing_values(): void
    {
        $this->withSubjectEvent(self::ROUTE_ON, ['requires_auth' => true]);

        $event = $this->fetchSchemas(self::TOKEN)->json('events')[self::SUBJECT_EVENT];

        $this->assertSame(['clicks', 'clicked_collection_link', true, ['dataset']], [$event['log_name'], $event['event'], $event['requires_auth'], $event['subject_types']]);
    }

    public function test_the_version_is_the_sha256_of_the_events_with_unescaped_slashes_and_unicode(): void
    {
        $content = $this->fetchSchemas(self::TOKEN)->getContent() ?: '';
        $body = json_decode($content, flags: JSON_THROW_ON_ERROR);

        $this->assertIsObject($body);
        $this->assertSame(hash('sha256', json_encode($body->events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), $body->version);
        // The body is encoded the same way, so it matches what the version was computed from.
        $this->assertStringContainsString('"pattern":"^/(?!/)', $content);
    }

    public function test_the_version_changes_only_when_the_events_change(): void
    {
        // Events change at runtime through the settings overrides, as the toggle command sets them.
        $this->withDatabaseSettings();
        $first = $this->fetchSchemas(self::TOKEN)->json('version');
        $again = $this->fetchSchemas(self::TOKEN)->json('version');
        app(EventSettingsRepository::class)->set('pages.viewed', false, null);
        $changed = $this->fetchSchemas(self::TOKEN)->json('version');

        $this->assertSame($first, $again);
        $this->assertNotSame($first, $changed);
    }

    public function test_the_response_has_laravels_default_cache_header_and_no_cors_headers(): void
    {
        // The package adds no CORS headers. Laravel's own CORS middleware would add them to any
        // path in cors.paths (by default `api/*`), so a host keeps the schema route out of it.
        config(['cors.paths' => []]);

        $response = $this->fetchSchemas(self::TOKEN);

        $response->assertOk();
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));
        $this->assertSame([], array_filter($response->headers->keys(), fn (string $name): bool => str_starts_with($name, 'access-control-')));
    }

    public function test_events_can_be_listed_again_once_tracking_is_back_on(): void
    {
        $this->publishWithRoute(['global.tracking_enabled' => false]);
        $this->assertSchemasHidden($this->fetchSchemas(self::TOKEN));

        config(['event-analytics.global.tracking_enabled' => true]);

        $this->assertSame(self::STUB_EVENTS, $this->eventKeys($this->fetchSchemas(self::TOKEN)));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Sends the request a front-end server sends, with the token header unless it is null.
     */
    private function fetchSchemas(?string $token): TestResponse
    {
        return $this->call('GET', self::SCHEMAS_URI, [], [], [], [...self::JSON_HEADERS, ...($token === null ? [] : [self::TOKEN_HEADER => $token])]);
    }

    private function assertSchemasHidden(TestResponse $response): void
    {
        $this->assertHidden($response, self::SCHEMAS_URI, 'GET');
    }

    /**
     * @return list<string>
     */
    private function eventKeys(TestResponse $response): array
    {
        $response->assertOk();

        return array_keys($response->json('events'));
    }

    /**
     * Republishes the stub with the route on, then these changes.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<string, array<string, mixed>>  $eventChanges
     */
    private function publishWithRoute(array $changes = [], array $eventChanges = []): void
    {
        $this->publishWith([...self::ROUTE_ON, ...$changes], $eventChanges);
    }

    /**
     * The database settings driver, with its table, so overrides can be set.
     */
    private function withDatabaseSettings(): void
    {
        (require self::SETTINGS_MIGRATION)->up();
        $this->publishWithRoute(['settings.driver' => DatabaseEventSettingsRepository::class]);
    }

    /**
     * The stub with these dot-notation changes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function configWith(array $changes): array
    {
        $config = self::stub();
        foreach ($changes as $key => $value) {
            Arr::set($config, $key, $value);
        }

        return $config;
    }
}
