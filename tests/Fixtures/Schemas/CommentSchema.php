<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Hdruk\EventAnalytics\Rules\SafeText;
use Hdruk\EventAnalytics\Schemas\Schema;

/**
 * An event with free text: the one place SafeText is used.
 */
final class CommentSchema extends Schema
{
    /**
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    public function rules(): array
    {
        return ['comment' => ['required', new SafeText(200)]];
    }
}
