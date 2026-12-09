<?php

namespace Hdruk\EventAnalytics\Facades;

use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Support\Facades\Facade;

/**
 * @see EventTracker
 */
final class EventAnalytics extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return EventTracker::class;
    }
}
