<?php

namespace Hdruk\EventAnalytics\Tracking;

use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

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

    /**
     * The row for an event: its description defaults to `<singular log name>_<event>`, the subject
     * and causer are kept as their morph class and key, and the time (default: now) is in UTC.
     *
     * @param  array<array-key, mixed>  $properties  the validated properties
     */
    public static function for(EventDefinition $definition, array $properties, ?Model $subject, ?Model $causer, ?CarbonImmutable $createdAt = null): self
    {
        return new self(
            logName: $definition->logName,
            event: $definition->event,
            description: $definition->description ?? Str::singular($definition->logName).'_'.$definition->event,
            properties: $properties,
            subjectType: $subject?->getMorphClass(),
            subjectId: self::morphKey($subject),
            causerType: $causer?->getMorphClass(),
            causerId: self::morphKey($causer),
            createdAt: ($createdAt ?? CarbonImmutable::now())->utc(),
        );
    }

    /**
     * The `"<log name>.<event>"` key the row is for.
     */
    public function key(): string
    {
        return "$this->logName.$this->event";
    }

    private static function morphKey(?Model $model): int|string|null
    {
        $key = $model?->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }
}
