<?php

namespace Hdruk\EventAnalytics\Tracking;

use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;

/**
 * The outcome of a tracking call.
 */
final readonly class TrackResult
{
    /**
     * @param  ?TrackReason  $reason  set only for Skipped and Failed
     * @param  ?int  $activityId  set only for Written
     * @param  array<string, list<string>>|null  $errors  set only for Failed(invalid_properties): messages keyed
     *                                                    `properties.<path>` (a size failure on `properties`), never values
     */
    public function __construct(
        public TrackStatus $status,
        public ?TrackReason $reason = null,
        public ?int $activityId = null,
        public ?array $errors = null,
    ) {}
}
