<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Illuminate\Database\Eloquent\Model;

/** Invalid as a subjects enum: int-backed. */
enum IntSubject: int implements TrackableSubject
{
    case Thing = 1;

    public function modelClass(): string
    {
        return Model::class;
    }
}
