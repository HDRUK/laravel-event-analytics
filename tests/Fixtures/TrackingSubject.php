<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures;

use Hdruk\EventAnalytics\Contracts\TrackableSubject;

/** The product's subjects enum, as a product would write it. */
enum TrackingSubject: string implements TrackableSubject
{
    case Dataset = 'dataset';
    case User = 'user';

    public function modelClass(): string
    {
        return match ($this) {
            self::Dataset => Dataset::class,
            self::User => User::class,
        };
    }
}
