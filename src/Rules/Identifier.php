<?php

namespace Hdruk\EventAnalytics\Rules;

/**
 * A machine identifier, such as a form or filter key: lowercase letters, digits and underscores.
 */
final class Identifier extends HardenedRule
{
    protected function pattern(): string
    {
        return '^[a-z0-9_]+$';
    }

    protected function maxLength(): int
    {
        return 64;
    }

    protected function message(): string
    {
        return 'The :attribute must be 1 to 64 lowercase letters, digits or underscores.';
    }

    protected function passesServerChecks(string $value): bool
    {
        // None: the pattern and the maximum length are the whole rule.
        return true;
    }
}
