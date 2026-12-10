<?php

namespace Hdruk\EventAnalytics\Settings;

use Hdruk\EventAnalytics\Registry\EventDefinition;

/**
 * An event's per-event overrides, as a settings repository returns them. A null value means the
 * registry's value applies: enabledFor() and trackCauserFor() give the effective values.
 */
final readonly class EventSettings
{
    public function __construct(
        public ?bool $enabled,
        public ?bool $trackCauser,
    ) {}

    /**
     * Whether the event is enabled: the override if there is one, otherwise the registry's value.
     * The global tracking switch, checked first, can still turn tracking off.
     */
    public function enabledFor(EventDefinition $definition): bool
    {
        return $this->enabled ?? $definition->enabled;
    }

    /**
     * Whether the event stores its causer: the override if there is one, otherwise the registry's
     * value. The global attribution switch, checked first, can still turn the causer off.
     */
    public function trackCauserFor(EventDefinition $definition): bool
    {
        return $this->trackCauser ?? $definition->trackCauser;
    }
}
