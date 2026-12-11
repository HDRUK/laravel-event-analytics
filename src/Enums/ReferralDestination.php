<?php

namespace Hdruk\EventAnalytics\Enums;

/**
 * The default allowed `destination` values for clicks.clicked_referral_link.
 * Removing a case is a breaking change, released only in a MAJOR version. Products with other
 * destinations override ReferralLinkSchema::destinations() in a subclass instead of changing
 * this enum.
 */
enum ReferralDestination: string
{
    case Gateway = 'gateway';
    case Cds = 'cds';
}
