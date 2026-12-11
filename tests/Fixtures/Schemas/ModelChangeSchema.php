<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Hdruk\EventAnalytics\Schemas\Schema;

/**
 * A server schema for updated(): `array` rules with no `field.*` rules keep everything under them,
 * as a server schema may.
 */
final class ModelChangeSchema extends Schema
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['before' => ['array'], 'after' => ['array']];
    }
}
