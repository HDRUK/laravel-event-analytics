<?php

namespace Hdruk\EventAnalytics\Gates;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Illuminate\Container\Container;
use Laravel\Pennant\Feature;
use RuntimeException;

/**
 * Reads the two global switches from Pennant flags in the null scope, named by
 * `global.pennant.tracking_flag` and `global.pennant.attribution_flag`. Needs laravel/pennant.
 *
 * A flag that is neither defined in code nor stored is a driver error, not "switched off": the
 * tracker then skips the event with `gate_error` and reports it, so a missing seed is noticed.
 */
class PennantTrackingGate implements TrackingGate
{
    /**
     * @throws RuntimeException when the tracking flag is neither defined in code nor stored
     */
    public function trackingEnabled(): bool
    {
        return $this->active('global.pennant.tracking_flag');
    }

    /**
     * @throws RuntimeException when the attribution flag is neither defined in code nor stored
     */
    public function attributionEnabled(): bool
    {
        return $this->active('global.pennant.attribution_flag');
    }

    /**
     * @param  'global.pennant.tracking_flag'|'global.pennant.attribution_flag'  $flagKey
     */
    private function active(string $flagKey): bool
    {
        $flag = ConfigDefaults::read($flagKey);
        $active = Feature::for(null)->active($flag);

        // Recorded by a listener during the lookup above, or by an earlier lookup in this request.
        if (Container::getInstance()->make(UnknownPennantFlags::class)->isUnknown($flag)) {
            throw new RuntimeException("The Pennant flag named in $flagKey is neither defined in code nor stored.");
        }

        return $active;
    }
}
