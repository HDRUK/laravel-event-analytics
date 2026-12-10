<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Hdruk\EventAnalytics\Schemas\ReferralLinkSchema;

/** A product's referral link schema: the package's, with its own destinations. */
final class ProductReferralLinkSchema extends ReferralLinkSchema
{
    protected function destinations(): string
    {
        return ProductDestination::class;
    }
}
