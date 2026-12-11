<?php

namespace Hdruk\EventAnalytics\Contracts;

use Hdruk\EventAnalytics\Settings\EventSettings;

/**
 * Per-event overrides of `enabled` and `track_causer`. The class named in `settings.driver` is
 * resolved from the container.
 *
 * The package only passes keys of registered events (an EventDefinition's `key`), so `$key` is
 * always a non-empty, lowercase `log_name.event`.
 */
interface EventSettingsRepository
{
    /**
     * The overrides for an event; a null value means the registry's value applies.
     *
     * @param  non-empty-lowercase-string  $key
     */
    public function get(string $key): EventSettings;

    /**
     * @param  non-empty-lowercase-string  $key
     */
    public function set(string $key, ?bool $enabled, ?bool $trackCauser): void;

    /**
     * @param  non-empty-lowercase-string  $key
     */
    public function reset(string $key): void;
}
