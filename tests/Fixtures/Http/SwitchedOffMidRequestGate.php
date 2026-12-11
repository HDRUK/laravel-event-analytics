<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Http;

use Hdruk\EventAnalytics\Contracts\TrackingGate;

/**
 * A gate whose tracking switch is turned off while a request is running: on for the first
 * check (EnsureTrackingEnabled), off from the second (the tracker's).
 */
final class SwitchedOffMidRequestGate implements TrackingGate
{
    public static int $checks = 0;

    public function trackingEnabled(): bool
    {
        return ++self::$checks === 1;
    }

    public function attributionEnabled(): bool
    {
        return true;
    }
}
