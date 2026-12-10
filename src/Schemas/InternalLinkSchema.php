<?php

namespace Hdruk\EventAnalytics\Schemas;

use Hdruk\EventAnalytics\Rules\SafePath;

/**
 * Properties of the default clicks.clicked_internal_link event: the path the link went to, and
 * the page it was on.
 */
class InternalLinkSchema extends Schema
{
    /**
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    public function rules(): array
    {
        return [
            'destination_path' => ['required', new SafePath],
            'source_path' => ['required', new SafePath],
        ];
    }
}
