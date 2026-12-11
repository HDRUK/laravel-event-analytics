<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Illuminate\Database\Eloquent\Model;

/** A valid subjects enum shape: string-backed and implementing TrackableSubject. */
enum StringSubject: string implements TrackableSubject
{
    case Thing = 'thing';

    public function modelClass(): string
    {
        return Model::class;
    }
}
