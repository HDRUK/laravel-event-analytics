<?php

namespace Hdruk\EventAnalytics\Contracts;

use Hdruk\EventAnalytics\Settings\EventSettings;

/**
 * Per-event overrides of `enabled` and `track_causer`. The class named in `settings.driver` is
 * resolved from the container.
 */
interface EventSettingsRepository
{
    /** The overrides for an event; a null value means the registry's value applies. */
    public function get(string $key): EventSettings;

    public function set(string $key, ?bool $enabled, ?bool $trackCauser): void;

    public function reset(string $key): void;
}
