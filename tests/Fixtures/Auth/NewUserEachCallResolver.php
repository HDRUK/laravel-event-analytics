<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Auth;

use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Resolves a different user on every call, so a test can tell which call's user was stored.
 */
final class NewUserEachCallResolver implements ResolvesTrackingUser
{
    public function user(Request $request): ?Authenticatable
    {
        return User::create();
    }
}
