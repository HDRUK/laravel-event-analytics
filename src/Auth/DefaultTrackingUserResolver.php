<?php

namespace Hdruk\EventAnalytics\Auth;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;

/**
 * The user signed in on the guard named in `http.guard` (null: the default guard).
 */
final class DefaultTrackingUserResolver implements ResolvesTrackingUser
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function user(Request $request): ?Authenticatable
    {
        $guard = ConfigDefaults::read('http.guard');

        return $this->auth->guard(is_string($guard) ? $guard : null)->user();
    }
}
