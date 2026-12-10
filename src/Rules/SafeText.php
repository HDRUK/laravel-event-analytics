<?php

namespace Hdruk\EventAnalytics\Rules;

use InvalidArgumentException;

/**
 * Free text, for the rare event that needs it: an explicit maximum, no leading = + - @, tab or
 * carriage return (which spreadsheets may run as a formula on export), and no < or >. Free text
 * can carry personal data, so an event that uses it needs a privacy review.
 *
 * The sanitiser removes tabs and carriage returns from HTTP input already; the check here matters
 * for server calls, which skip the sanitiser.
 */
final class SafeText extends HardenedRule
{
    /** @var positive-int */
    private readonly int $max;

    /**
     * @param  int  $max  the most characters a value may have: at least 1
     *
     * @throws InvalidArgumentException when max is less than 1
     */
    public function __construct(int $max)
    {
        if ($max < 1) {
            throw new InvalidArgumentException('SafeText max must be at least 1.');
        }

        $this->max = $max;
    }

    protected function pattern(): string
    {
        return '^(?![=+\-@\t\r])[^<>]*$';
    }

    protected function maxLength(): int
    {
        return $this->max;
    }

    protected function message(): string
    {
        return "The :attribute must be text of at most {$this->max} characters, not starting with = + - @, a tab or a carriage return, and without < or >.";
    }

    protected function passesServerChecks(string $value): bool
    {
        // None: the pattern and the maximum length are the whole rule.
        return true;
    }
}
