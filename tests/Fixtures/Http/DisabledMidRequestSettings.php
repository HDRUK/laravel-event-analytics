<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Http;

use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Settings\EventSettings;

/**
 * Settings in which an event is disabled while a request is running: enabled for the first
 * lookup (the envelope's event rule), disabled from the second (the tracker's).
 */
final class DisabledMidRequestSettings implements EventSettingsRepository
{
    public static int $lookups = 0;

    public function get(string $key): EventSettings
    {
        return new EventSettings(++self::$lookups === 1, null);
    }

    public function set(string $key, ?bool $enabled, ?bool $trackCauser): void {}

    public function reset(string $key): void {}
}
