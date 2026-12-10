<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A product's own rule object: valid Laravel, but outside the exportable rule subset. */
final class UppercaseRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || strtoupper($value) !== $value) {
            $fail('The :attribute must be upper case.');
        }
    }
}
