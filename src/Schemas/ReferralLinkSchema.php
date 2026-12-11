<?php

namespace Hdruk\EventAnalytics\Schemas;

/**
 * Properties of the default clicks.clicked_referral_link event. Not final, so that
 * products can extend it.
 */
class ReferralLinkSchema extends Schema
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
