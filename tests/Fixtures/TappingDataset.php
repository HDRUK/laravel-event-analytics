<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures;

use Spatie\Activitylog\Contracts\Activity;

/**
 * A dataset whose model changes the activities Spatie logs about it, as a host using Spatie's
 * own logging might. The package's rows must not be changed by it.
 */
class TappingDataset extends Dataset
{
    protected $table = 'datasets';

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $activity->setAttribute('description', 'changed_by_the_host');
    }
}
