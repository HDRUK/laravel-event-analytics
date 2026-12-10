<?php

namespace Hdruk\EventAnalytics\Gates;

use Laravel\Pennant\Events\FeatureUpdated;
use Laravel\Pennant\Events\FeatureUpdatedForAllScopes;
use Laravel\Pennant\Events\UnknownFeatureResolved;

/**
 * The Pennant flags found unknown (neither defined in code nor stored) in the null scope, so
 * PennantTrackingGate can report them on every lookup.
 *
 * Pennant fires UnknownFeatureResolved only on a flag's first lookup: it then caches the flag as
 * false. Without this record, a second track call in the same request would read that false as
 * "switched off" rather than a gate error. The container binds this class as scoped, so it is
 * reset when Pennant flushes its cache: on each Octane request and each queue job.
 *
 * @internal
 */
final class UnknownPennantFlags
{
    /** @var array<string, true> flag name => true */
    private array $unknown = [];

    public function recordUnknown(UnknownFeatureResolved $event): void
    {
        if ($event->scope === null) {
            $this->unknown[$event->feature] = true;
        }
    }

    /**
     * A flag activated or deactivated in the null scope, or in every scope, is stored from then on.
     */
    public function recordUpdated(FeatureUpdated|FeatureUpdatedForAllScopes $event): void
    {
        if ($event instanceof FeatureUpdatedForAllScopes || $event->scope === null) {
            unset($this->unknown[$event->feature]);
        }
    }

    public function isUnknown(string $flag): bool
    {
        return $this->unknown[$flag] ?? false;
    }
}
