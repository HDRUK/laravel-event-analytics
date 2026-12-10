<?php

namespace Hdruk\EventAnalytics\Tracking;

use Carbon\CarbonImmutable;

/**
 * A validated event, ready to write: everything ActivityWriter needs, as scalars, so a row can be
 * written without reloading any model.
 */
final readonly class PendingEvent
{
    /**
     * @param  non-empty-lowercase-string  $logName
     * @param  non-empty-lowercase-string  $event
     * @param  non-empty-string  $description
     * @param  array<array-key, mixed>  $properties  the validated properties
     * @param  CarbonImmutable  $createdAt  in UTC
     */
    public function __construct(
        public string $logName,
        public string $event,
        public string $description,
        public array $properties,
        public ?string $subjectType,
        public int|string|null $subjectId,
        public ?string $causerType,
        public int|string|null $causerId,
        public CarbonImmutable $createdAt,
    ) {}
}
