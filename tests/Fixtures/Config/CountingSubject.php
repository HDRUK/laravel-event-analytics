<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;

/** A valid subjects enum that counts its modelClass() calls in ModelClassCalls. */
enum CountingSubject: string implements TrackableSubject
{
    case First = 'first';
    case Second = 'second';

    public function modelClass(): string
    {
        ModelClassCalls::$count++;

        return Dataset::class;
    }
}
