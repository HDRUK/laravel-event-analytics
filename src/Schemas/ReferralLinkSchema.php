<?php

namespace Hdruk\EventAnalytics\Schemas;

use BackedEnum;
use Hdruk\EventAnalytics\Enums\ReferralDestination;
use Hdruk\EventAnalytics\Rules\SafePath;
use Hdruk\EventAnalytics\Rules\SafeUrl;
use Illuminate\Validation\Rule;

/**
 * Properties of the default clicks.clicked_referral_link event: where the link went, and the
 * page it was on.
 *
 * Not final: a product with other destinations extends it, overrides destinations() to return
 * its own enum, and points the event's `schema` at the subclass in its published config.
 */
class ReferralLinkSchema extends Schema
{
    /**
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    public function rules(): array
    {
        return [
            'destination' => ['required', Rule::enum($this->destinations())],
            'destination_url' => ['required', new SafeUrl],
            'source_path' => ['required', new SafePath],
        ];
    }

    /**
     * The enum whose backing values are the allowed `destination` values.
     *
     * @return class-string<BackedEnum>
     */
    protected function destinations(): string
    {
        return ReferralDestination::class;
    }
}
