<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Spatie\Activitylog\Models\Activity;

/** A host's activity model with UUID keys, which the package doesn't support. */
final class UuidActivity extends Activity
{
    use HasUuids;
}
