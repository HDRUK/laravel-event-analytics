<?php

namespace Hdruk\EventAnalytics\Schemas;

/**
 * A schema with no properties, for events that store no properties (e.g. users.created).
 */
class EmptySchema extends Schema
{
    /**
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    public function rules(): array
    {
        return [];
    }
}
