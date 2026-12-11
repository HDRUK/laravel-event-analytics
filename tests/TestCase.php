<?php

namespace Hdruk\EventAnalytics\Tests;

use Hdruk\EventAnalytics\EventAnalyticsServiceProvider;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @return list<class-string<ServiceProvider>>
     */
    protected function getPackageProviders($app): array
    {
        return [EventAnalyticsServiceProvider::class];
    }
}
