<?php

namespace Hdruk\EventAnalytics\Settings;

/**
 * An event's per-event overrides. A null value means the registry's value applies.
 */
final readonly class EventSettings
{
    public function __construct(
        public ?bool $enabled,
        public ?bool $trackCauser,
    ) {}
}
