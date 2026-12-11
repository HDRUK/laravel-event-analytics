<?php

namespace Hdruk\EventAnalytics\Schemas;

use Closure;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\ValidationRuleParser;

/**
 * Normalises validated properties before they are stored, so each property is stored in one form,
 * whatever the caller sent.
 *
 * Why: Laravel's validator is lenient. `integer` accepts "5", " 5" and true; `boolean` accepts 1,
 * 0, "1" and "0"; and no rule but `required` checks an empty or whitespace-only string.
 * Validation keeps that leniency, so server code, and values that middleware extracts from query
 * strings and route parameters (always strings), can be tracked without casting first. But
 * stored properties are what reports filter and aggregate on: a count stored as 5 in one row and
 * "5" in the next, or as "", makes every report cast and guard. So once the properties have
 * passed validation:
 *
 * - an `integer` (or `int`) value is stored as an int;
 * - a `boolean` (or `bool`) value as true or false;
 * - an empty or whitespace-only string is left out, as if it was never sent, and removed from a
 *   list's values. "No value" then has one form, a missing key. (Under `required`, Laravel's
 *   validator has already rejected it.)
 *
 * If that changed anything, the result is validated again, so what is stored always passes the
 * schema's rules: a list whose `min` or `required` counted its empty values is rejected, as is a
 * conversion that breaks a rule ("007" under `integer|digits:3` would be stored as 7).
 *
 * Only top-level properties and a list's values (`name.*`) are normalised, which is every property
 * an interaction schema can have; nested properties and other values are stored as validated.
 * A `Rule::enum` value is stored as validated: an enum case is stored as its backing value when
 * encoded, but an int-backed enum's value sent as "2" stays "2" (converting it would mean reading
 * the rule's enum class from a protected property).
 *
 * This is the only place stored values are changed, and Schema::validate() its only caller:
 * remove that call to store values exactly as validated.
 */
final class PropertyNormaliser
{
    /**
     * @param  array<array-key, mixed>  $validated  the properties, as $validate returned them
     * @param  array<array-key, mixed>  $rules  the schema's rules()
     * @param  Closure(array<array-key, mixed>): array<array-key, mixed>  $validate  the schema's validation, to run again
     * @return array<array-key, mixed>
     *
     * @throws ValidationException when the normalised properties no longer pass the rules
     */
    public static function normalise(array $validated, array $rules, Closure $validate): array
    {
        $normalised = [];

        foreach ($validated as $property => $value) {
            if (self::isEmptyText($value)) {
                continue;
            }

            if (is_array($value) && array_key_exists("$property.*", $rules)) {
                $valuesType = self::typeRule($rules["$property.*"]);
                $kept = array_filter($value, fn (mixed $each): bool => ! self::isEmptyText($each));
                // A list is renumbered; a map (`array` with `name.*` rules) keeps its keys.
                $kept = array_is_list($value) ? array_values($kept) : $kept;
                $value = array_map(fn (mixed $each): mixed => self::convert($each, $valuesType), $kept);
            }

            $normalised[$property] = self::convert($value, self::typeRule($rules[$property] ?? null));
        }

        return $normalised === $validated ? $normalised : $validate($normalised);
    }

    private static function isEmptyText(mixed $value): bool
    {
        return is_string($value) && trim($value) === '';
    }

    /**
     * The value as its type rule's type. Only values the rule accepted get here, so each cast
     * keeps the value's meaning: "5" to 5, true to 1, "0" to false.
     *
     * @param  'integer'|'boolean'|null  $type
     */
    private static function convert(mixed $value, ?string $type): mixed
    {
        return match (true) {
            $value === null => null,
            $type === 'integer' => (int) $value,
            $type === 'boolean' => (bool) $value,
            default => $value,
        };
    }

    /**
     * The property's type rule, when it is one whose values are converted.
     *
     * @return 'integer'|'boolean'|null
     */
    private static function typeRule(mixed $ruleSet): ?string
    {
        foreach ((new ValidationRuleParser([]))->explode(['rule' => $ruleSet ?? []])->rules['rule'] ?? [] as $rule) {
            $type = match (is_string($rule) ? ValidationRuleParser::parse($rule)[0] : null) {
                'Integer' => 'integer',
                'Boolean' => 'boolean',
                default => null,
            };

            if ($type !== null) {
                return $type;
            }
        }

        return null;
    }
}
