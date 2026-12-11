<?php

namespace Hdruk\EventAnalytics\Tests;

use Hdruk\EventAnalytics\EventAnalyticsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const STUB = __DIR__.'/../config/event-analytics.php';

    /** The package's config name: config('event-analytics'). */
    protected const CONFIG_KEY = 'event-analytics';

    /** An event in the stub's registry, for tests that need an existing event entry. */
    protected const STUB_EVENT = 'pages.viewed';

    /** A string where a Channel case is required: an invalid channel. */
    protected const STRING_CHANNEL = 'interaction';

    /** @var list<array{level: string, message: string}> every log entry written during the test */
    protected array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['events']->listen(MessageLogged::class, function (MessageLogged $entry): void {
            $this->logged[] = ['level' => $entry->level, 'message' => $entry->message];
        });
    }

    /**
     * @return list<class-string<ServiceProvider>>
     */
    protected function getPackageProviders($app): array
    {
        return [EventAnalyticsServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        // Log entries are still dispatched (and recorded in $logged) but never written to disk.
        $app['config']->set('logging.default', 'null');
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
     * The package stub, freshly evaluated, as a project would publish it.
     *
     * @return array<string, mixed>
     */
    protected static function stub(): array
    {
        return require self::STUB;
    }
}
