<?php

namespace Hdruk\EventAnalytics\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Finds the user a request is made by, if any. The class named in `http.user_resolver` replaces
 * the default resolver.
 */
interface ResolvesTrackingUser
{
    public function user(Request $request): ?Authenticatable;
}
