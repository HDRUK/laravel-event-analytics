<?php

namespace Hdruk\EventAnalytics\Enums;

/**
 * The outcome of a tracking call, held by TrackResult.
 */
enum TrackStatus
{
    case Written;
    case Deferred;
    case Queued;
    case Skipped;
    case Failed;
}
