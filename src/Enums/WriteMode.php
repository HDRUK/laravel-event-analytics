<?php

namespace Hdruk\EventAnalytics\Enums;

/**
 * When a validated event's row is written. Validation always runs synchronously.
 */
enum WriteMode: string
{
    /** Written during the request, inside any open transaction on the activitylog connection. */
    case Sync = 'sync';

    /** Written after the response, in the same process, through Laravel's defer(). */
    case Defer = 'defer';

    /** Written by a queue worker, through the WriteTrackedEvent job. */
    case Queue = 'queue';
}
