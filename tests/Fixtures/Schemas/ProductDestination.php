<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

/** A product's own referral destinations, replacing the package's ReferralDestination. */
enum ProductDestination: string
{
    case Portal = 'portal';
}
