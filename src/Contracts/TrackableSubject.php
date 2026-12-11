<?php

namespace Hdruk\EventAnalytics\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Implemented by the product's subjects enum: a string-backed enum whose backing values are the
 * subject types HTTP callers may send, named in the `subjects` config key.
 */
interface TrackableSubject
{
    /**
     * @return class-string<Model>
     */
    public function modelClass(): string;
}
