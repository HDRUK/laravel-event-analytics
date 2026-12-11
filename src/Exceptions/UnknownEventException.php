<?php

namespace Hdruk\EventAnalytics\Exceptions;

use RuntimeException;

/**
 * An event key that isn't in the published config's events.
 */
final class UnknownEventException extends RuntimeException
{
    public static function forKey(string $key): self
    {
        return new self("Unknown event \"$key\": it is not in the published config.");
    }
}
