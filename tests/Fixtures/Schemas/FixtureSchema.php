<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Hdruk\EventAnalytics\Schemas\Schema;

/** A schema for registry tests, so they don't depend on the package's default schemas. */
class FixtureSchema extends Schema
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
