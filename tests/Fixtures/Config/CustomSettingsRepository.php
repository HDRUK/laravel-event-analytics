<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Settings\EventSettings;

final class CustomSettingsRepository implements EventSettingsRepository
{
    public function get(string $key): EventSettings
    {
        return new EventSettings(null, null);
    }

    public function set(string $key, ?bool $enabled, ?bool $trackCauser): void {}

    public function reset(string $key): void {}
}
