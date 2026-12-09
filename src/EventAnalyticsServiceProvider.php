<?php

namespace Hdruk\EventAnalytics;

use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Support\ServiceProvider;

final class EventAnalyticsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The config is publish-only: the package stub is a template and is
        // never merged into the runtime config, so mergeConfigFrom() must not be called here.
        $this->app->singleton(EventTracker::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/event-analytics.php' => $this->app->configPath('event-analytics.php'),
            ], 'event-analytics-config');
        }
    }
}
