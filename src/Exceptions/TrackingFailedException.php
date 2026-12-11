<?php

namespace Hdruk\EventAnalytics\Exceptions;

use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use RuntimeException;
use Throwable;

/**
 * A tracking call that didn't write its row, as reported, or as strict mode throws a driver or
 * write error. It holds the event key, the status, the reason and the class of the exception that
 * caused it, never a value: the cause itself (whose message can hold SQL bindings or input) is
 * chained only when strict mode throws in the local and testing environments.
 */
final class TrackingFailedException extends RuntimeException
{
    /**
     * @param  class-string<Throwable>  $causeClass
     */
    public function __construct(
        public readonly string $key,
        public readonly TrackStatus $status,
        public readonly TrackReason $reason,
        public readonly string $causeClass,
        ?Throwable $previous = null,
    ) {
        parent::__construct("Tracking \"$key\" ended {$status->name}({$reason->value}), caused by $causeClass.", previous: $previous);
    }
}
