<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\TrackingGate;

final class CustomTrackingGate implements TrackingGate
{
    public function trackingEnabled(): bool
    {
        return true;
    }

    public function attributionEnabled(): bool
    {
        return true;
    }
}
