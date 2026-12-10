<?php

namespace Hdruk\EventAnalytics\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A string rule whose limits can be exported as JSON Schema. The pattern it exports is the one it
 * enforces, so the front-end check and the server check can't drift apart. Checks a pattern can't
 * express go in passesServerChecks(), and run only on the server.
 */
abstract class HardenedRule implements ValidationRule
{
    /**
     * The pattern, in the syntax PHP and JavaScript share, without delimiters or flags.
     *
     * @return non-empty-string
     */
    abstract protected function pattern(): string;

    /**
     * @return positive-int the most characters (Unicode code points) a value may have
     */
    abstract protected function maxLength(): int;

    /**
     * The message for a rejected value. It names the attribute, never the value.
     *
     * @return non-empty-string
     */
    abstract protected function message(): string;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->passes($value)) {
            $fail($this->message());
        }
    }

    /**
     * @return array{type: 'string', maxLength: positive-int, pattern: non-empty-string}
     */
    public function toJsonSchema(): array
    {
        return ['type' => 'string', 'maxLength' => $this->maxLength(), 'pattern' => $this->pattern()];
    }

    /**
     * Checks a JSON Schema pattern can't express, which only the server runs. Each rule states
     * its own, even when it has none, so none is ever left out by accident.
     */
    abstract protected function passesServerChecks(string $value): bool;

    private function passes(mixed $value): bool
    {
        // The u flag makes invalid UTF-8 fail the match (preg_match returns false); the D flag
        // makes $ match only at the very end, as it does in JavaScript.
        return is_string($value)
            && preg_match('{'.$this->pattern().'}Du', $value) === 1
            && mb_strlen($value) <= $this->maxLength()
            && $this->passesServerChecks($value);
    }
}
