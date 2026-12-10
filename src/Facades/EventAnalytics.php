<?php

namespace Hdruk\EventAnalytics\Facades;

use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Hdruk\EventAnalytics\Tracking\PendingEvent;
use Hdruk\EventAnalytics\Tracking\TrackResult;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * The EventTracker singleton. Each annotation is copied from an EventTracker public method, with
 * its `@param` types and defaults; FacadeMethodAnnotationsTest checks the method and parameter
 * names match, in order.
 *
 * @method static bool trackingEnabled()
 * @method static TrackResult track(string $key, array<array-key, mixed> $properties = [], Model|null $subject = null, array{causer?: Authenticatable|null, created_at?: CarbonImmutable|null} $options = [])
 * @method static PendingEvent validate(string $key, array<array-key, mixed> $properties = [], Model|null $subject = null)
 * @method static TrackResult viewed(string $logName, Model|null $subject = null, array<array-key, mixed> $properties = [])
 * @method static TrackResult created(string $logName, Model $subject, array<array-key, mixed> $properties = [])
 * @method static TrackResult updated(string $logName, Model $subject, array<array-key, mixed> $before, array<array-key, mixed> $after)
 * @method static TrackResult deleted(string $logName, Model $subject, array<array-key, mixed> $properties = [])
 * @method static TrackResult restored(string $logName, Model $subject, array<array-key, mixed> $properties = [])
 * @method static TrackResult custom(string $logName, string $event, Model|null $subject = null, array<array-key, mixed> $properties = [])
 *
 * @see EventTracker
 */
final class EventAnalytics extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return EventTracker::class;
    }
}
