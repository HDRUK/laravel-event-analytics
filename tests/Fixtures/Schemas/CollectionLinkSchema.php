<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Hdruk\EventAnalytics\Rules\SafePath;
use Hdruk\EventAnalytics\Schemas\Schema;

/**
 * A click on a link to a collection, as a product might record it: the page the link was on.
 */
final class CollectionLinkSchema extends Schema
{
    /**
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    public function rules(): array
    {
        return ['source_path' => ['required', new SafePath]];
    }
}
