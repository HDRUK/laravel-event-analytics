<?php

namespace Hdruk\EventAnalytics\Settings;

use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use LogicException;

/**
 * The default settings repository: read-only, with no overrides, so the registry's values apply.
 */
final class ConfigEventSettingsRepository implements EventSettingsRepository
{
    public function get(string $key): EventSettings
    {
        return new EventSettings(null, null);
    }

    public function set(string $key, ?bool $enabled, ?bool $trackCauser): void
    {
        throw new LogicException('The config settings repository is read-only.');
    }

    public function reset(string $key): void
    {
        throw new LogicException('The config settings repository is read-only.');
    }
}
