<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

final class CustomUserResolver implements ResolvesTrackingUser
{
    public function user(Request $request): ?Authenticatable
    {
        return null;
    }
}
