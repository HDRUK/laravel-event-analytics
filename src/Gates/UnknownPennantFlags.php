<?php

namespace Hdruk\EventAnalytics\Gates;

use Laravel\Pennant\Events\UnknownFeatureResolved;

/**
 * The Pennant flags found unknown (neither defined in code nor stored) in the null scope, so
 * PennantTrackingGate can report them on every lookup.
 *
 * Pennant fires UnknownFeatureResolved only on a flag's first lookup: it then caches the flag as
 * false. Without this record, a second track call in the same request would read that false as
 * "switched off" rather than a gate error. The container binds this class as scoped, so it is
 * reset when Pennant flushes its cache: on each Octane request and each queue job. A flag
 * activated later in the same request or job stays unknown until then.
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

    public function isUnknown(string $flag): bool
    {
        return $this->unknown[$flag] ?? false;
    }
}
