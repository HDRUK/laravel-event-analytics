<?php

namespace Hdruk\EventAnalytics\Schemas;

use Hdruk\EventAnalytics\Rules\SafePath;

/**
 * Properties of the default pages.viewed event: the path viewed, without its query string.
 */
class PageViewedSchema extends Schema
{
    /**
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    public function rules(): array
    {
        return [
            'path' => ['required', new SafePath],
        ];
    }
}
