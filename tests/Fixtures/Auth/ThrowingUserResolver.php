<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Auth;

use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use RuntimeException;

/** A resolver that fails, as one decoding a malformed token might. */
final class ThrowingUserResolver implements ResolvesTrackingUser
{
    public function user(Request $request): ?Authenticatable
    {
        throw new RuntimeException(TestCase::SENTINEL);
    }
}
