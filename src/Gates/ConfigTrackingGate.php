<?php

namespace Hdruk\EventAnalytics\Gates;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Contracts\TrackingGate;

/**
 * The default gate: reads `global.tracking_enabled` and `global.attribution_enabled`.
 */
final class ConfigTrackingGate implements TrackingGate
{
    public function trackingEnabled(): bool
    {
        return ConfigDefaults::read('global.tracking_enabled') === true;
    }

    public function attributionEnabled(): bool
    {
        return ConfigDefaults::read('global.attribution_enabled') === true;
    }
}
