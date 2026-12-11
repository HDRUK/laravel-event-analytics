<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;

/** Implements TrackableSubject but is a class, not an enum, so it is not a valid subjects setting. */
final class ClassSubject implements TrackableSubject
{
    public function modelClass(): string
    {
        return Dataset::class;
    }
}
