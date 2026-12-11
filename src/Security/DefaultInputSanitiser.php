<?php

namespace Hdruk\EventAnalytics\Security;

use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * Cleans every string in untrusted input, array keys included, before it is validated:
 *
 * 1. Rejects invalid UTF-8 rather than repairing it.
 * 2. Removes control characters (C0, DEL and C1), including NUL, tab and newline.
 * 3. Removes bidi and invisible formatting characters (U+200B–U+200F, U+202A–U+202E,
 *    U+2060–U+2069, U+FEFF).
 * 4. Normalises to NFC, after removing, so no removed character can keep a letter and its
 *    accent apart.
 * 5. Trims surrounding whitespace.
 *
 * It never changes what a value means (no escaping, no truncating): anything it can't clean
 * safely is rejected. A key that cleaning would change is rejected too, so two keys can never
 * merge into one. Numbers, booleans and null are left as they are: they hold no characters to
 * clean, and validation checks their type. Anything JSON can't decode to, such as an object (an
 * uploaded file, for example) or a resource, is rejected.
 *
 * Errors are on the dotted path of the value; for a key, on the path of the array holding it
 * (`input` at the top level). They never include the value.
 */
final class DefaultInputSanitiser implements SanitisesInput
{
    /** The error key for a bad key at the top level of the input. */
    private const ROOT = 'input';

    public const INVALID_VALUE = 'must be valid UTF-8.';

    public const INVALID_TYPE = 'must be text, a number, true, false, null, or a list or object of these.';

    public const INVALID_KEY = 'contains a key that is not valid UTF-8 or would be changed by sanitising.';

    /** Control characters (C0, DEL and C1), and the bidi and invisible formatting characters. */
    private const REMOVE = '/[\p{Cc}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u';

    /** Whitespace, ASCII and Unicode, at either end. */
    private const SURROUNDING_WHITESPACE = '/^[\s\p{Z}]+|[\s\p{Z}]+$/Du';

    public function sanitise(array $input): array
    {
        return $this->sanitiseArray($input, '');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    private function sanitiseArray(array $input, string $path): array
    {
        $output = [];
        foreach ($input as $key => $value) {
            if (is_string($key) && $this->clean($key) !== $key) {
                throw ValidationException::withMessages([$path === '' ? self::ROOT : $path => self::INVALID_KEY]);
            }

            $valuePath = $path === '' ? "$key" : "$path.$key";

            $output[$key] = match (true) {
                is_string($value) => $this->clean($value) ?? throw ValidationException::withMessages([$valuePath => self::INVALID_VALUE]),
                is_array($value) => $this->sanitiseArray($value, $valuePath),
                is_int($value) || is_float($value) || is_bool($value) || $value === null => $value,
                default => throw ValidationException::withMessages([$valuePath => self::INVALID_TYPE]),
            };
        }

        return $output;
    }

    /**
     * The cleaned string, or null when it isn't valid UTF-8.
     */
    private function clean(string $value): ?string
    {
        // preg_replace() returns null for invalid UTF-8 (the u flag), which is then rejected, never
        // repaired.
        $removed = preg_replace(self::REMOVE, '', $value);
        if ($removed === null) {
            return null;
        }

        // Normalising after removing, so a letter and its accent with a removed character between
        // them are combined; then trimming, so whitespace a removed character left at either end
        // goes too.
        $normalised = Normalizer::normalize($removed, Normalizer::FORM_C);

        return $normalised === false ? null : preg_replace(self::SURROUNDING_WHITESPACE, '', $normalised);
    }
}
