<?php

namespace Hdruk\EventAnalytics\Export;

use BackedEnum;
use Hdruk\EventAnalytics\Rules\HardenedRule;
use Illuminate\Validation\ClosureValidationRule;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\InvokableValidationRule;
use Illuminate\Validation\NestedRules;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationRuleParser;
use InvalidArgumentException;
use ReflectionEnum;
use ReflectionException;
use ReflectionProperty;
use stdClass;

/**
 * Converts a schema's Laravel rules to JSON Schema, and lists the rules it can't convert.
 *
 * Nothing is ever dropped: convert() converts the whole schema, or throws if any rule is outside
 * the exportable rule subset. problems() lists every such rule, for config validation, which
 * rejects the config before anything is exported. An interaction event's schema must stay within
 * the subset, because the front-end validates against the export, and because rules outside it
 * either can't be expressed or are unsafe over HTTP.
 *
 * Properties are flat: a top-level name, or `name.*` for the values of a list. Each property has
 * exactly one type rule; `max` and `min` may limit a string, integer or list, and `required` and
 * `nullable` may be added.
 *
 * Rules are read with Laravel's own rule parser, so rule names ignore case, and `int` and `bool`
 * are `integer` and `boolean` (but not `INT` or `BOOL`, which Laravel's validator can't run).
 */
final class RulesToJsonSchema
{
    private const CANT_EXPRESS = 'it can\'t be expressed in JSON Schema';

    /** The type rules written as strings, by lower-case name, with the JSON Schema each gives. */
    private const TYPES = [
        'string' => ['type' => 'string'],
        'integer' => ['type' => 'integer'],
        'boolean' => ['type' => 'boolean'],
        'list' => ['type' => 'array'],
        'uuid' => ['type' => 'string', 'format' => 'uuid'],
    ];

    /** The JSON Schema keyword each of min and max sets, by the type rule's name. */
    private const LIMITS = [
        'string' => ['min' => 'minLength', 'max' => 'maxLength'],
        'integer' => ['min' => 'minimum', 'max' => 'maximum'],
        'list' => ['min' => 'minItems', 'max' => 'maxItems'],
    ];

    /**
     * The problems found by the current problems() or convert() call.
     *
     * @var list<array{property: string, rule: string|null, reason: string}>
     */
    private array $problems = [];

    /**
     * Every rule or property outside the exportable rule subset, in property order; empty when
     * the rules are all within it. Never throws.
     *
     * Each problem names the property, the rule, and the reason. The rule is null when the
     * problem is with the property as a whole, such as a badly formed name or a missing type rule.
     *
     * @param  array<array-key, mixed>  $rules  a schema's rules()
     * @return list<array{property: string, rule: string|null, reason: string}>
     */
    public function problems(array $rules): array
    {
        $this->convertProperties($rules);

        return $this->problems;
    }

    /**
     * The JSON Schema of the properties: one object, with a property for each top-level name. A
     * list's values (`name.*`) become that list's `items`, and the names of the required
     * properties are listed in `required`, which is left out when none is required.
     *
     * For example, these rules:
     *
     *     'path' => ['required', new SafePath],
     *     'destination' => ['nullable', Rule::enum(ReferralDestination::class)],
     *     'tags' => ['list', 'max:5'],
     *     'tags.*' => [new Identifier],
     *     'count' => ['integer', 'min:0'],
     *
     * convert to this, encoded as JSON (SafePath's pattern shortened):
     *
     *     {
     *       "type": "object",
     *       "additionalProperties": false,
     *       "properties": {
     *         "path": {"type": "string", "maxLength": 2048, "pattern": "^/(?!/)…$"},
     *         "destination": {"type": ["string", "null"], "enum": ["gateway", "cds", null]},
     *         "tags": {
     *           "type": "array",
     *           "maxItems": 5,
     *           "items": {"type": "string", "maxLength": 64, "pattern": "^[a-z0-9_]+$"}
     *         },
     *         "count": {"type": "integer", "minimum": 0}
     *       },
     *       "required": ["path"]
     *     }
     *
     * @param  array<array-key, mixed>  $rules  a schema's rules(), within the subset
     * @return array{type: 'object', additionalProperties: false, required?: non-empty-list<string>, properties: array<string, array<string, mixed>>|stdClass}
     *
     * @throws InvalidArgumentException when a rule is outside the subset
     */
    public function convert(array $rules): array
    {
        [$properties, $required] = $this->convertProperties($rules);
        if ($this->problems !== []) {
            throw new InvalidArgumentException('The rules are outside the exportable rule subset.');
        }

        // An empty properties array would encode as [], but properties must be a JSON object: {}.
        // required is left out when nothing is required.
        return array_merge([
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties === [] ? new stdClass : $properties,
        ], $required === [] ? [] : ['required' => $required]);
    }

    /**
     * Converts every property to JSON Schema, starting a fresh problem list.
     *
     * - A badly formed or nested property path gets a problem and is skipped.
     * - A list's values (`name.*`) are converted with the list itself, not as a property of
     *   their own.
     * - Every other property is converted, with a problem added for each rule outside the subset.
     *
     * Returns the properties' JSON Schema by name, and the names of the required properties.
     *
     * @param  array<array-key, mixed>  $rules
     * @return array{0: array<string, array<string, mixed>>, 1: list<string>}
     */
    private function convertProperties(array $rules): array
    {
        $this->problems = [];
        $properties = [];
        $required = [];

        foreach ($rules as $property => $ruleSet) {
            $property = (string) $property;

            // Check if the property name is valid: it should be a simple name or a list's values
            // (name.*). Nested properties are not allowed.
            if (preg_match('/^[^.*]+(\.\*)?$/D', $property) !== 1) {
                $this->addProblem($property, null, 'a property is a name, or name.* for the values of a list; nested properties are outside the subset');

                continue;
            }

            // A list's values (name.*): converted with the list itself, below. A problem here only
            // if there's no list at all.
            if (str_ends_with($property, '.*')) {
                $list = substr($property, 0, -2);
                if (! array_key_exists($list, $rules)) {
                    $this->addValuesWithoutListProblem($list);
                }

                continue;
            }

            // Convert the property itself to JSON Schema.
            $converted = $this->convertProperty($property, $ruleSet);

            // Merge the converted property schema with any list values schema.
            $properties[$property] = array_merge($converted['schema'], $this->convertListValues($property, $converted['type'], $rules));

            // If the property is required, add it to the list of required properties.
            if ($converted['required']) {
                $required[] = $property;
            }
        }

        return [$properties, $required];
    }

    /**
     * Converts a list's values' rules (`name.*`) and returns them as the list's `items` keyword;
     * nothing for a property that isn't a list.
     *
     * The values' rules are converted by convertProperty(), exactly as a property's own rules are,
     * so they are checked against the same subset: one type rule, the same allowed rules, and the
     * same problems for anything else. The one extra restriction is that the values can't
     * themselves be a list.
     *
     * Also adds a problem for a list without values' rules, and for values' rules on a property
     * that isn't a list.
     *
     * @param  array<array-key, mixed>  $rules
     * @return array{items?: array<string, mixed>}
     */
    private function convertListValues(string $property, ?string $type, array $rules): array
    {
        $hasValuesRules = array_key_exists("$property.*", $rules);

        // Not a list, and no values' rules: nothing to convert.
        if ($type !== 'list' && ! $hasValuesRules) {
            return [];
        }

        // Not a list, but has values' rules: add a problem and skip them.
        if ($type !== 'list') {
            $this->addValuesWithoutListProblem($property);

            return [];
        }

        // A list with no values' rules: add a problem and skip it.
        if (! $hasValuesRules) {
            $this->addProblem($property, 'list', 'everything under it would be stored unchecked; add field.* rules');

            return [];
        }

        // Convert the list's values exactly as a property is converted, with the same checks, then
        // reject a list of lists.
        $convertedValues = $this->convertProperty("$property.*", $rules["$property.*"]);
        if ($convertedValues['type'] === 'list') {
            $this->addProblem("$property.*", 'list', 'a list\'s values can\'t be lists');
        }

        return ['items' => $convertedValues['schema']];
    }

    /**
     * Converts one property's rules to JSON Schema. Each rule is one of:
     *
     * - a type rule (`string`, `integer`, `boolean`, `list`, `uuid`, `Rule::enum` or a rule class),
     *   which gives the schema;
     * - `max` or `min`, added to the schema once its type is known;
     * - `required`, which marks the property required;
     * - `nullable`, which lets the schema accept null;
     * - anything else, which adds a problem.
     *
     * With no type rule, or more than one, it adds a problem and returns an empty schema with a
     * null type. Returns the schema, the type rule's name (which convertListValues() checks for
     * `list`) and whether the property is required.
     *
     * @return array{schema: array<string, mixed>, type: string|null, required: bool}
     */
    private function convertProperty(string $property, mixed $ruleSet): array
    {
        $types = [];
        $limits = [];
        $required = false;
        $nullable = false;

        foreach ($this->splitIntoSingleRules($ruleSet) as $rule) {
            $name = self::ruleName($rule);
            if ($rule instanceof HardenedRule) {
                $types[] = [$name, $rule->toJsonSchema()];
            } elseif ($rule instanceof Enum) {
                $types[] = [$name, $this->enumJsonSchema($property, $rule)];
            } elseif (array_key_exists($name, self::TYPES)) {
                $types[] = [$name, self::TYPES[$name]];
            } elseif ($name === 'max' || $name === 'min') {
                $limits[] = $rule;
            } elseif ($name === 'required') {
                $required = true;
            } elseif ($name === 'nullable') {
                $nullable = true;
            } else {
                $this->addProblem($property, $name, self::whyNotAllowed($name));
            }
        }

        $typeCount = count($types);
        if ($typeCount !== 1) {
            $this->addProblem($property, null, $typeCount === 0
                ? 'it needs exactly one type rule (string, integer, boolean, list, uuid, Rule::enum or a rule class such as SafePath), and has none'
                : "it needs exactly one type rule, and has $typeCount: ".implode(', ', array_column($types, 0)));

            return ['schema' => [], 'type' => null, 'required' => $required];
        }

        [$type, $schema] = $types[0];
        $schema = $this->withMaxAndMin($property, $type, $schema, $limits);

        return ['schema' => $nullable ? self::allowingNull($schema) : $schema, 'type' => $type, 'required' => $required];
    }

    /**
     * The schema with each `max` and `min` rule's keyword added. The keyword depends on the type
     * rule: `maxLength`/`minLength` for a string, `maximum`/`minimum` for an integer, and
     * `maxItems`/`minItems` for a list.
     *
     * Adds a problem instead when the parameter isn't a whole number, when the same keyword is
     * set twice, or when the type rule has no such keyword: a boolean, a uuid, a `Rule::enum` or
     * a rule class (which sets its own maximum length).
     *
     * @param  array<string, mixed>  $schema
     * @param  list<mixed>  $limits  the max and min rules, as Laravel's parser gave them
     * @return array<string, mixed>
     */
    private function withMaxAndMin(string $property, string $type, array $schema, array $limits): array
    {
        foreach ($limits as $rule) {
            $name = self::ruleName($rule);
            $keyword = self::LIMITS[$type][$name] ?? null;
            $param = ValidationRuleParser::parse($rule)[1][0] ?? '';

            if ($keyword === null || isset($schema[$keyword]) || preg_match('/^-?\d+$/D', $param) !== 1) {
                $this->addProblem($property, $name, 'max and min take a whole number, at most once each, and only on a string, integer or list');
            } else {
                $schema[$keyword] = (int) $param;
            }
        }

        return $schema;
    }

    /**
     * The schema, also accepting null: `null` is added to its type and, for an enum, to its list
     * of values, as JSON Schema checks a value against both.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function allowingNull(array $schema): array
    {
        $enum = $schema['enum'] ?? null;

        return array_merge(
            $schema,
            ['type' => [$schema['type'], 'null']],
            is_array($enum) ? ['enum' => [...$enum, null]] : [],
        );
    }

    /**
     * The JSON Schema of a Rule::enum() rule: the type of the enum's backing values (`integer`
     * or `string`), and every backing value as the `enum` list.
     *
     * Adds a problem if the enum isn't backed, as its cases then have no values to export, or if
     * the rule uses only() or except(). Laravel has no getters for the rule's enum class or its
     * only() and except() lists, so they are read from the rule's own properties.
     *
     * @return array{type: 'integer'|'string', enum?: list<int|string>}
     */
    private function enumJsonSchema(string $property, Enum $rule): array
    {
        $enum = self::readProtectedProperty($rule, 'type');
        if (! is_string($enum) || ! is_subclass_of($enum, BackedEnum::class)) {
            $this->addProblem($property, 'Rule::enum', self::CANT_EXPRESS);

            return ['type' => 'string'];
        }

        if (self::readProtectedProperty($rule, 'only') !== [] || self::readProtectedProperty($rule, 'except') !== []) {
            $this->addProblem($property, 'Rule::enum', 'only() and except() are outside the subset; use an enum with just the allowed cases');
        }

        $type = (string) (new ReflectionEnum($enum))->getBackingType() === 'int' ? 'integer' : 'string';

        return ['type' => $type, 'enum' => array_map(fn (BackedEnum $case): int|string => $case->value, $enum::cases())];
    }

    /**
     * Why a rule is outside the subset, as shown in the config problem, with what to use instead
     * where there is something. Rules without a reason of their own can't be expressed in JSON
     * Schema.
     */
    private static function whyNotAllowed(string $name): string
    {
        return match ($name) {
            'url' => 'it accepts javascript: and data: URLs; use SafeUrl',
            'array' => 'objects are outside the subset; use flat properties, or list with field.* rules for a list of values',
            'numeric' => 'decimal numbers are outside the subset; use integer (in a smaller unit, such as milliseconds), or a rule class with a decimal pattern if the value must be a decimal',
            'in' => 'use Rule::enum with an enum of the allowed values',
            'regex' => 'use a rule class (a HardenedRule) for a pattern',
            'exists', 'unique' => 'it queries the database, which over HTTP would let a caller probe which records exist',
            default => self::CANT_EXPRESS,
        };
    }

    /**
     * A property's rule set, as a pipe string or an array, split into single rules by Laravel's
     * own rule parser, the one its validator uses: strings such as 'max:5', and rule objects.
     *
     * Laravel wraps some rule objects, such as a HardenedRule, in its own class; they are
     * unwrapped, so the original class can be recognised. Rule::when() and Rule::forEach() come
     * first, as they are set aside before parsing.
     *
     * @return list<mixed>
     */
    private function splitIntoSingleRules(mixed $ruleSet): array
    {
        $rules = [];

        // Rule::when() and Rule::forEach() are resolved against the data being validated, which an
        // export has none of. They can't be expressed in JSON Schema, and the parser can't read
        // them without data, so they are set aside first.
        if (! is_string($ruleSet)) {
            $ruleSet = is_array($ruleSet) ? $ruleSet : [$ruleSet];
            foreach ($ruleSet as $index => $rule) {
                if ($rule instanceof ConditionalRules || $rule instanceof NestedRules) {
                    $rules[] = $rule;
                    unset($ruleSet[$index]);
                }
            }
        }

        // One property's rules at a time, under a plain key: without data, the parser drops rules
        // whose key has a wildcard.
        foreach ((new ValidationRuleParser([]))->explode(['rule' => $ruleSet])->rules['rule'] ?? [] as $rule) {
            // An empty rule, as in 'string|', is skipped, as Laravel's validator skips it.
            if (! is_string($rule) || trim($rule) !== '') {
                $rules[] = $rule instanceof InvokableValidationRule ? $rule->invokable() : $rule;
            }
        }

        return $rules;
    }

    /**
     * A rule's name, used both to recognise the rule and in problem messages: a string rule's
     * lower-case name, or a label for a rule object (such as `Rule::enum`, or the class name).
     *
     * A string rule's name is taken as written, lower-cased: Laravel's parser turns names into
     * StudlyCase and drops their underscores (`not_in` becomes `NotIn`), which would read badly
     * in a message. The one exception is where the parser reads the name as another rule:
     * Laravel treats `int` and `Int` as `integer`, and `bool` and `Bool` as `boolean`, so when
     * the parser returns `Integer` or `Boolean`, that name is used instead. `INT` and `BOOL` are
     * not mapped by Laravel, whose validator then throws on them, so they keep their own names
     * and are rejected here too.
     */
    private static function ruleName(mixed $rule): string
    {
        if (! is_string($rule)) {
            return match (true) {
                $rule instanceof ConditionalRules => 'Rule::when',
                $rule instanceof NestedRules => 'Rule::forEach',
                $rule instanceof Enum => 'Rule::enum',
                $rule instanceof ClosureValidationRule => 'Closure',
                default => get_debug_type($rule),
            };
        }

        $parsed = ValidationRuleParser::parse($rule)[0];

        return in_array($parsed, ['Integer', 'Boolean'], true) ? strtolower($parsed) : strtolower(trim(explode(':', $rule)[0]));
    }

    /**
     * Adds a problem for values' rules (`name.*`) whose property has no list rule, or no rules at
     * all.
     */
    private function addValuesWithoutListProblem(string $list): void
    {
        $this->addProblem("$list.*", null, "field.* rules need a list rule on $list");
    }

    /**
     * Adds a problem to the list problems() returns. Nothing is logged.
     */
    private function addProblem(string $property, ?string $rule, string $reason): void
    {
        $this->problems[] = ['property' => $property, 'rule' => $rule, 'reason' => $reason];
    }

    /**
     * One of a rule object's own properties, which Laravel gives no getter for; null if it has none
     * by that name.
     */
    private static function readProtectedProperty(object $rule, string $name): mixed
    {
        try {
            return (new ReflectionProperty($rule, $name))->getValue($rule);
        } catch (ReflectionException) {
            return null;
        }
    }
}
