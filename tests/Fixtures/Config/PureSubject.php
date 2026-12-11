<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Illuminate\Database\Eloquent\Model;

/** Invalid as a subjects enum: not backed. */
enum PureSubject implements TrackableSubject
{
    case Thing;

    public function modelClass(): string
    {
        return Model::class;
    }
}
