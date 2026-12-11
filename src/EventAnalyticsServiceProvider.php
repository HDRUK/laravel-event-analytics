<?php

namespace Hdruk\EventAnalytics;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Support\ServiceProvider;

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
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/event-analytics.php' => $this->app->configPath('event-analytics.php'),
            ], 'event-analytics-config');
        }

        $this->registerRoutes();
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
