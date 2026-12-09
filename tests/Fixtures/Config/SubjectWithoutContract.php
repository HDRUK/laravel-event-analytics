<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

/** Invalid as a subjects enum: doesn't implement TrackableSubject. */
enum SubjectWithoutContract: string
{
    case Thing = 'thing';
}
