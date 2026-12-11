<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Auth;

use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/** Resolves a user that isn't an Eloquent model, as a token-based resolver might. */
final class GenericUserResolver implements ResolvesTrackingUser
{
    public function user(Request $request): ?Authenticatable
    {
        return new GenericUser(['id' => 7]);
    }
}
