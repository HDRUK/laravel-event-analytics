<?php

namespace Hdruk\EventAnalytics\Tests;

use Hdruk\EventAnalytics\EventAnalyticsServiceProvider;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Hdruk\EventAnalytics\Settings\EventSettings;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\ModelClassCalls;
use Hdruk\EventAnalytics\Tests\Fixtures\Http\DisabledMidRequestSettings;
use Hdruk\EventAnalytics\Tests\Fixtures\Http\SwitchedOffMidRequestGate;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ConfigurableSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\DatasetsListedSchema;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as FoundationApplication;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\PennantServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const STUB = __DIR__.'/../config/event-analytics.php';

    protected const SETTINGS_MIGRATION = __DIR__.'/../database/migrations/create_tracked_event_settings_table.php.stub';

    /** The package's config name: config('event-analytics'). */
    protected const CONFIG_KEY = 'event-analytics';

    /** A value that must never appear in a message, a report, a log entry or command output. */
    public const SENTINEL = 'SENTINEL-VALUE-7f3a';

    /** An event in the stub's registry, for tests that need an existing event entry. */
    protected const STUB_EVENT = 'pages.viewed';

    /** A string where a Channel case is required: an invalid channel. */
    protected const STRING_CHANNEL = 'interaction';

    /**
     * Whether the test class runs with laravel/pennant registered, on its in-memory store, so an
     * undefined flag is the gate's own error.
     */
    protected const USES_PENNANT = false;

    /** @var list<array{level: string, message: string}> every log entry written during the test */
    protected array $logged = [];

    /**
     * Every combination of the tracking and attribution switches.
     *
     * @return iterable<string, array{0: bool, 1: bool}>
     */
    public static function switchCombinations(): iterable
    {
        yield 'both on' => [true, true];
        yield 'tracking on, attribution off' => [true, false];
        yield 'tracking off, attribution on' => [false, true];
        yield 'both off' => [false, false];
    }

    /**
     * An environment where strict mode is on by default, and one where it is off.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function strictAndNonStrictEnvironments(): iterable
    {
        yield 'testing (strict by default)' => ['testing'];
        yield 'production (not strict)' => ['production'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['events']->listen(MessageLogged::class, function (MessageLogged $entry): void {
            $this->logged[] = ['level' => $entry->level, 'message' => $entry->message];
        });
    }

    /**
     * Fixtures the config names by class keep their state in static properties: it is cleared
     * after every test, here in one place, so none leaks into the next.
     */
    protected function tearDown(): void
    {
        ConfigurableSchema::reset();
        DatasetsListedSchema::reset();
        DisabledMidRequestSettings::$lookups = 0;
        ModelClassCalls::$count = 0;
        SwitchedOffMidRequestGate::$checks = 0;
        Container::setInstance($this->app);
        Facade::setFacadeApplication($this->app);

        parent::tearDown();
    }

    /**
     * A copy of the application made the current container, as Octane does for each request.
     */
    protected function sandbox(): FoundationApplication
    {
        $sandbox = clone $this->app;
        Container::setInstance($sandbox);
        Facade::setFacadeApplication($sandbox);
        $sandbox->instance('app', $sandbox);
        $sandbox->instance(Container::class, $sandbox);

        return $sandbox;
    }

    /**
     * @return list<class-string<ServiceProvider>>
     */
    protected function getPackageProviders($app): array
    {
        return [EventAnalyticsServiceProvider::class, ...(static::USES_PENNANT ? [PennantServiceProvider::class] : [])];
    }

    protected function getEnvironmentSetUp($app): void
    {
        // Log entries are still dispatched (and recorded in $logged) but never written to disk.
        $app['config']->set('logging.default', 'null');

        if (static::USES_PENNANT) {
            $app['config']->set('pennant.default', 'array');
        }
    }

    /**
     * Every test starts unpublished, even after the config has been published into the Testbench
     * skeleton to try the commands locally (see CONTRIBUTING.md). Unset straight after the
     * skeleton's config files are loaded, before any test publishes its own.
     */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->offsetUnset(self::CONFIG_KEY);
    }

    /**
     * Sets the project's published config. Pass $app from a #[DefineEnvironment] method, so the
     * config is in place before the provider boots; without it, the running application is used.
     *
     * @param  array<string, mixed>  $config
     */
    protected function publish(array $config, ?Application $app = null): void
    {
        ($app ?? $this->app)['config']->set(self::CONFIG_KEY, $config);
    }

    /**
     * Publishes the stub with some keys changed. Event fields are changed separately, because an
     * event key's dot can't be part of a dot-notation path.
     *
     * @param  array<string, mixed>  $changes  dot-notation key => value
     * @param  array<string, array<string, mixed>>  $eventChanges  event key => field => value
     * @param  Application|null  $app  as for publish()
     */
    protected function publishWith(array $changes = [], array $eventChanges = [], ?Application $app = null): void
    {
        $config = self::stub();
        foreach ($changes as $key => $value) {
            Arr::set($config, $key, $value);
        }
        foreach ($eventChanges as $event => $fields) {
            $config['events'][$event] = [...$config['events'][$event] ?? [], ...$fields];
        }

        $this->publish($config, $app);
    }

    /**
     * Creates the settings table, and makes DatabaseEventSettingsRepository the settings driver
     * of the published config.
     */
    protected function useDatabaseSettings(): void
    {
        (require self::SETTINGS_MIGRATION)->up();

        config([self::CONFIG_KEY.'.settings.driver' => DatabaseEventSettingsRepository::class]);
    }

    /**
     * The stub with its events and subjects replaced.
     *
     * @param  array<string, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    protected static function withEvents(array $events, ?string $subjects = null): array
    {
        return [...self::stub(), 'events' => $events, 'subjects' => $subjects];
    }

    /**
     * Strict, unlike assertEquals() on the objects, which would treat false and null as equal.
     */
    protected function assertOverrides(?bool $enabled, ?bool $trackCauser, EventSettings $settings): void
    {
        $this->assertSame(['enabled' => $enabled, 'trackCauser' => $trackCauser], ['enabled' => $settings->enabled, 'trackCauser' => $settings->trackCauser]);
    }

    /**
     * The package stub, freshly evaluated, as a project would publish it.
     *
     * @return array<string, mixed>
     */
    protected static function stub(): array
    {
        return require self::STUB;
    }
}
