<?php

namespace Hdruk\EventAnalytics\Contracts;

/**
 * The two global switches. The class named in `global.driver` is resolved from the container.
 */
interface TrackingGate
{
    /** The global "event tracking" switch. */
    public function trackingEnabled(): bool;

    /** The global "user tracking" switch: whether the causer is stored. */
    public function attributionEnabled(): bool;
}
