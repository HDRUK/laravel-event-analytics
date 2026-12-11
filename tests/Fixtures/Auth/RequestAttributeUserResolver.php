<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Auth;

use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/** Finds the user in the request it is given, so a test can tell which request was used. */
final class RequestAttributeUserResolver implements ResolvesTrackingUser
{
    public const ATTRIBUTE = 'tracking_user';

    public function user(Request $request): ?Authenticatable
    {
        $user = $request->attributes->get(self::ATTRIBUTE);

        return $user instanceof Authenticatable ? $user : null;
    }
}
