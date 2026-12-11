<?php

namespace Hdruk\EventAnalytics;

use Hdruk\EventAnalytics\Auth\DefaultTrackingUserResolver;
use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Console\Commands\ExportCommand;
use Hdruk\EventAnalytics\Console\Commands\ListCommand;
use Hdruk\EventAnalytics\Console\Commands\ToggleCommand;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Gates\UnknownPennantFlags;
use Hdruk\EventAnalytics\Http\Middleware\TrackEvent;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Hdruk\EventAnalytics\Security\DefaultInputSanitiser;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\Events\FeatureUpdated;
use Laravel\Pennant\Events\FeatureUpdatedForAllScopes;
use Laravel\Pennant\Events\UnknownFeatureResolved;

final class EventAnalyticsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The config is publish-only: the package stub is a template and is
        // never merged into the runtime config, so mergeConfigFrom() must not be called here.
        $this->app->singleton(EventTracker::class);

        // One validator per process: it validates the config on first use and keeps the result.
        $this->app->singletonIf(ConfigValidator::class);

        // One registry per process: it builds the events from the config on first use.
        $this->app->singleton(EventRegistry::class);

        // The classes the config names, resolved from the container on each use, so a host can
        // bind them or give them dependencies.
        $this->app->bind(TrackingGate::class, fn (Application $app): TrackingGate => $this->makeDriver($app, 'global.driver'));
        $this->app->bind(EventSettingsRepository::class, fn (Application $app): EventSettingsRepository => $this->makeDriver($app, 'settings.driver'));
        $this->app->bind(ResolvesTrackingUser::class, fn (Application $app): ResolvesTrackingUser => $this->makeDriver($app, 'http.user_resolver', DefaultTrackingUserResolver::class));
        $this->app->bind(SanitisesInput::class, fn (Application $app): SanitisesInput => $this->makeDriver($app, 'http.sanitiser', DefaultInputSanitiser::class));

        // Scoped: reset on each Octane request and queue job, as Pennant's own cache is.
        $this->app->scoped(UnknownPennantFlags::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/event-analytics.php' => $this->app->configPath('event-analytics.php'),
            ], 'event-analytics-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations/create_tracked_event_settings_table.php.stub' => $this->settingsMigrationPath(),
            ], 'event-analytics-migrations');

            // Registered whether or not the config is published: each command checks it first.
            $this->commands([ListCommand::class, ToggleCommand::class, ExportCommand::class]);
        }

        $this->listenForUnknownPennantFlags();
        $this->registerMiddlewareAlias();
        $this->registerRoutes();
    }

    /**
     * The class a driver key names, from the container. The config is validated first, so an
     * invalid or unpublished config throws InvalidConfigException rather than failing to resolve.
     * $default is used when the key is null.
     *
     * @param  class-string|null  $default
     */
    private function makeDriver(Application $app, string $key, ?string $default = null): mixed
    {
        $app->make(ConfigValidator::class)->ensureValid();

        return $app->make(ConfigDefaults::read($key) ?? $default);
    }

    /**
     * Where the settings migration is published: the copy already published, if there is one,
     * so publishing again never adds a second migration that creates the same table.
     */
    private function settingsMigrationPath(): string
    {
        $published = glob($this->app->databasePath('migrations/*_create_tracked_event_settings_table.php')) ?: [];

        return $published[0] ?? $this->app->databasePath('migrations/'.date('Y_m_d_His').'_create_tracked_event_settings_table.php');
    }

    /**
     * Records Pennant flags found unknown, for PennantTrackingGate. Only when Pennant is installed.
     */
    private function listenForUnknownPennantFlags(): void
    {
        if (! class_exists(UnknownFeatureResolved::class)) {
            return;
        }

        $events = $this->app->make(Dispatcher::class);
        $events->listen(UnknownFeatureResolved::class, fn (UnknownFeatureResolved $event) => $this->app->make(UnknownPennantFlags::class)->recordUnknown($event));
        $events->listen([FeatureUpdated::class, FeatureUpdatedForAllScopes::class], fn (FeatureUpdated|FeatureUpdatedForAllScopes $event) => $this->app->make(UnknownPennantFlags::class)->recordUpdated($event));
    }

    /**
     * Registers `track-event:{key}` when the config is published, valid or not: it is validated on
     * first use. Without a published config, a route using the alias fails with Laravel's own
     * error.
     */
    private function registerMiddlewareAlias(): void
    {
        if ($this->app->make(ConfigValidator::class)->isPublished(config('event-analytics'))) {
            $this->app->make(Router::class)->aliasMiddleware('track-event', TrackEvent::class);
        }
    }

    /**
     * Registers the HTTP routes when the config is published and its route keys are valid. Only
     * the route keys are checked here: booting never validates, or throws for, the whole config.
     */
    private function registerRoutes(): void
    {
        $config = config('event-analytics');
        $validator = $this->app->make(ConfigValidator::class);

        if ($validator->isPublished($config) && $validator->routeProblems($config) === []) {
            $this->loadRoutesFrom(__DIR__.'/../routes/event-analytics.php');
        }
    }
}
