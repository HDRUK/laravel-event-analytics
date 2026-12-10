<?php

namespace Hdruk\EventAnalytics\Schemas;

use Hdruk\EventAnalytics\Rules\Identifier;

/**
 * Properties of the default searches.filtered event: the keys of the filters used, never the
 * search terms or filter values.
 */
class SearchFilteredSchema extends Schema
{
    /**
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    public function rules(): array
    {
        return [
            'filter_keys' => ['required', 'list', 'max:50'],
            'filter_keys.*' => ['required', new Identifier],
        ];
    }
}
