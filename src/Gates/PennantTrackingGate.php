<?php

namespace Hdruk\EventAnalytics\Gates;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Laravel\Pennant\Feature;

/**
 * Reads the two global switches from Pennant flags in the null scope, named by
 * `global.pennant.tracking_flag` and `global.pennant.attribution_flag`. Needs laravel/pennant.
 */
class PennantTrackingGate implements TrackingGate
{
    public function trackingEnabled(): bool
    {
        return $this->active('global.pennant.tracking_flag');
    }

    public function attributionEnabled(): bool
    {
        return $this->active('global.pennant.attribution_flag');
    }

    private function active(string $flagKey): bool
    {
        return Feature::for(null)->active((string) ConfigDefaults::read($flagKey));
    }
}
