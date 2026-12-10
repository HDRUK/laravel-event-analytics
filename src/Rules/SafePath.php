<?php

namespace Hdruk\EventAnalytics\Rules;

/**
 * A site path: an RFC 3986 path starting with a single /, with no query string or fragment, so
 * secrets in query strings are never stored and //host can't point elsewhere.
 */
final class SafePath extends HardenedRule
{
    protected function pattern(): string
    {
        return "^/(?!/)[A-Za-z0-9\\-._~!$&'()*+,;=:@%/]*$";
    }

    protected function maxLength(): int
    {
        return 2048;
    }

    protected function message(): string
    {
        return 'The :attribute must be a path starting with a single /, with no query string, fragment or spaces, of at most 2048 characters.';
    }

    protected function passesServerChecks(string $value): bool
    {
        // None: the pattern and the maximum length are the whole rule.
        return true;
    }
}
