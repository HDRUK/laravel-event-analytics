<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Hdruk\EventAnalytics\Schemas\Schema;

/**
 * A server schema every entry point can be given valid and invalid properties for: `updated()`
 * always sends `before` and `after`, and the others send `after` themselves. An empty or missing
 * `after` is invalid.
 */
final class RequiredChangeSchema extends Schema
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['before' => ['array'], 'after' => ['required', 'array']];
    }
}
