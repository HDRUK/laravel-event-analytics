<?php

namespace Hdruk\EventAnalytics\Rules;

use Illuminate\Support\Str;

/**
 * An http or https URL with no username or password. The exported pattern allows only a
 * lower-case http or https scheme and rejects spaces, <, > and ". On the server, Laravel's own URL
 * check (as for the `url:http,https` rule) and the username check run as well.
 */
final class SafeUrl extends HardenedRule
{
    protected function pattern(): string
    {
        return '^https?://[^\s<>"]+$';
    }

    protected function maxLength(): int
    {
        return 2048;
    }

    protected function message(): string
    {
        return 'The :attribute must be an http or https URL without a username or password, of at most 2048 characters.';
    }

    protected function passesServerChecks(string $value): bool
    {
        return Str::isUrl($value, ['http', 'https']) && ! $this->hasUserInfo($value);
    }

    /**
     * Whether the authority (between :// and the first /, ? or #) has a user:pass@ part. An @
     * later in the URL, in its path or query, is allowed.
     */
    private function hasUserInfo(string $url): bool
    {
        return preg_match('{^https?://[^/?#]*@}', $url) === 1;
    }
}
