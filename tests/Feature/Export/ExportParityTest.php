<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Export;

use Hdruk\EventAnalytics\Export\RulesToJsonSchema;
use Hdruk\EventAnalytics\Rules\Identifier;
use Hdruk\EventAnalytics\Rules\SafePath;
use Hdruk\EventAnalytics\Rules\SafeText;
use Hdruk\EventAnalytics\Rules\SafeUrl;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Tests\Feature\Schemas\DefaultSchemaTestCase;
use Hdruk\EventAnalytics\Tests\Feature\Schemas\FormSubmittedSchemaTest;
use Hdruk\EventAnalytics\Tests\Feature\Schemas\InternalLinkSchemaTest;
use Hdruk\EventAnalytics\Tests\Feature\Schemas\PageViewedSchemaTest;
use Hdruk\EventAnalytics\Tests\Feature\Schemas\ReferralLinkSchemaTest;
use Hdruk\EventAnalytics\Tests\Feature\Schemas\SearchFilteredSchemaTest;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ConfigurableSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\Priority;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ProductDestination;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The server's validation and the exported JSON Schema agree, for every combination of the
 * exportable rule subset and for every default interaction schema:
 *
 * - what the server stores always passes the export, except STORED_AS_SENT. The server accepts
 *   more than the export (Laravel's `integer` accepts "5", and no rule but `required` checks
 *   empty text), but stores it normalised (PropertyNormaliser), so a stored row matches the
 *   export;
 * - what the export accepts, the server accepts, except where the server checks more than JSON
 *   Schema can express. Each such case must match one of SERVER_ONLY_CHECKS.
 *
 * Unknown properties are rejected by the export and dropped by the server, so they pass the
 * first check, not the second; they are left out of the payloads.
 *
 * The payloads are JSON, decoded once as an array for the server, as Laravel decodes a request,
 * and once as objects for the JSON Schema validator, so `[]` and `{}` stay distinct.
 */
final class ExportParityTest extends TestCase
{
    /** The draft the export is checked against: the first that defines format: uuid. */
    private const DRAFT = 'https://json-schema.org/draft/2019-09/schema';

    private const MAX_BYTES = 65536;

    private const PROPERTY = 'p';

    /** Why the server may reject what the export accepts. */
    private const SERVER_ONLY_CHECKS = [
        'required' => 'required rejects an empty value, which JSON Schema\'s required accepts',
        'SafeUrl' => 'SafeUrl\'s URL and username checks can\'t be expressed in JSON Schema',
        'uuid' => 'format: uuid is only an annotation in JSON Schema 2019-09, unless the validator asserts formats',
        'emptyListValues' => 'empty text is left out of a list, so the list\'s min or required counts only its other values; JSON Schema counts them all',
        'newline' => 'this validator\'s $ matches before a trailing newline, as PHP\'s does; a browser\'s doesn\'t',
    ];

    /**
     * Why the server may store what the export rejects: the one value the normaliser doesn't
     * convert.
     */
    private const STORED_AS_SENT = 'an int-backed enum\'s value sent as a string or a boolean is stored as sent; Laravel\'s rule accepts it, and the normaliser doesn\'t convert enums';

    /** JSON values sent for each property, alone and in lists. */
    private const VALUES = [
        '"abc"', '""', '"  "', '5', '-3', '0', '1', '2', '5.0', '5.5', '"5"', '"1"', '"0"', '" 5"', '"+5"',
        '"0x1A"', '"1e3"', '1e3', 'true', 'false', '"true"', 'null', '[]', '{}', '["a"]', '{"a":1}',
        '"123e4567-e89b-12d3-a456-426614174000"', '"123E4567-E89B-12D3-A456-426614174000"', '"portal"',
        '"/a"', '"//evil"', '"https://example.org"', '"https://u@example.org"', '"https://"',
        '"a_b"', '"A B"', '"=x"', '"<b>"', '"x\n"',
    ];

    /** Each set of modifiers combined with each type rule. */
    private const MODIFIERS = [[], ['required'], ['nullable'], ['required', 'nullable']];

    protected function tearDown(): void
    {
        ConfigurableSchema::reset();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: list<mixed>}>
     */
    public static function typeRules(): iterable
    {
        yield 'string' => [['string']];
        yield 'integer' => [['integer']];
        yield 'boolean' => [['boolean']];
        yield 'uuid' => [['uuid']];
        yield 'string-backed enum' => [[Rule::enum(ProductDestination::class)]];
        yield 'int-backed enum' => [[Rule::enum(Priority::class)]];
        yield 'SafePath' => [[new SafePath]];
        yield 'SafeUrl' => [[new SafeUrl]];
        yield 'Identifier' => [[new Identifier]];
        yield 'SafeText' => [[new SafeText(10)]];
    }

    /**
     * @param  list<mixed>  $typeRules
     */
    #[DataProvider('typeRules')]
    public function test_the_server_and_the_export_agree_for_every_combination(array $typeRules): void
    {
        $disagreements = [];

        foreach (self::MODIFIERS as $modifiers) {
            foreach (self::ruleSets($modifiers, $typeRules) as $rules) {
                foreach (self::VALUES as $value) {
                    foreach (["{\"p\":$value}", "{\"p\":[$value]}", "{\"p\":[$value,$value,$value]}", '{}'] as $json) {
                        $disagreement = $this->disagreement($rules, $json);
                        if ($disagreement !== null) {
                            $disagreements[] = $disagreement;
                        }
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($disagreements)));
    }

    /**
     * @return iterable<string, array{0: class-string<DefaultSchemaTestCase>}>
     */
    public static function defaultSchemas(): iterable
    {
        foreach ([PageViewedSchemaTest::class, ReferralLinkSchemaTest::class, InternalLinkSchemaTest::class, FormSubmittedSchemaTest::class, SearchFilteredSchemaTest::class] as $test) {
            yield class_basename($test) => [$test];
        }
    }

    /**
     * @param  class-string<DefaultSchemaTestCase>  $test
     */
    #[DataProvider('defaultSchemas')]
    public function test_the_server_and_the_export_agree_for_each_default_interaction_schema(string $test): void
    {
        $rules = self::defaultSchema($test)->rules();
        $disagreements = [];

        foreach ([...$test::validPayloads(), ...$test::invalidPayloads()] as $name => $case) {
            $json = json_encode($case[0] === [] ? (object) [] : $case[0]);
            // A payload that isn't valid UTF-8 can't be sent as JSON.
            if ($json === false) {
                continue;
            }

            $disagreement = $this->disagreement($rules, $json);
            if ($disagreement !== null) {
                $disagreements[] = "$name: $disagreement";
            }
        }

        $this->assertSame([], $disagreements);
    }

    public function test_the_export_accepts_the_normalised_value_of_a_lenient_one(): void
    {
        // A guard that the combinations exercise normalisation: the export rejects "5" as sent,
        // and accepts the 5 the server stores.
        $schema = $this->exportedSchema([self::PROPERTY => ['integer']]);

        $this->assertFalse($this->exportAccepts($schema, '{"p":"5"}'));
        $this->assertSame([self::PROPERTY => 5], $this->stored([self::PROPERTY => ['integer']], '{"p":"5"}'));
        $this->assertTrue($this->exportAccepts($schema, '{"p":5}'));
    }

    /**
     * Each way the type rule can be used: as a property, with max and min where they apply, and as
     * a list's values.
     *
     * @param  list<string>  $modifiers
     * @param  list<mixed>  $typeRules
     * @return list<array<string, list<mixed>>>
     */
    private static function ruleSets(array $modifiers, array $typeRules): array
    {
        $sets = [
            [self::PROPERTY => [...$modifiers, ...$typeRules]],
            [self::PROPERTY => [...$modifiers, 'list'], self::PROPERTY.'.*' => $typeRules],
            [self::PROPERTY => [...$modifiers, 'list', 'max:2', 'min:1'], self::PROPERTY.'.*' => $typeRules],
        ];

        if (in_array($typeRules[0], ['string', 'integer'], true)) {
            $sets[] = [self::PROPERTY => [...$modifiers, ...$typeRules, 'max:3', 'min:1']];
        }

        return $sets;
    }

    /**
     * How the server and the export disagree on the payload, or null when they agree.
     *
     * @param  array<string, mixed>  $rules
     */
    private function disagreement(array $rules, string $json): ?string
    {
        $schema = $this->exportedSchema($rules);
        $stored = $this->stored($rules, $json);
        $label = json_encode(array_map(fn (mixed $ruleSet): mixed => array_map(self::describe(...), (array) $ruleSet), $rules))." $json";

        if ($stored !== null && ! $this->exportAccepts($schema, json_encode((object) $stored, JSON_THROW_ON_ERROR)) && ! self::intEnumValueStoredAsSent($rules, $stored)) {
            return "$label: the server stores ".json_encode($stored).', which the export rejects';
        }

        if ($stored === null && $this->exportAccepts($schema, $json) && self::serverOnlyCheck($rules, $json) === null) {
            return "$label: the export accepts it, the server rejects it, and no server-only check explains why";
        }

        return null;
    }

    /**
     * Which of SERVER_ONLY_CHECKS explains the server rejecting the payload, or null for none.
     *
     * @param  array<string, mixed>  $rules
     */
    private static function serverOnlyCheck(array $rules, string $json): ?string
    {
        $payload = json_decode($json, true);
        $values = $payload[self::PROPERTY] ?? null;
        $ruleSets = [...(array) ($rules[self::PROPERTY] ?? []), ...(array) ($rules[self::PROPERTY.'.*'] ?? [])];

        $empty = fn (mixed $value): bool => $value === null || $value === [] || (is_string($value) && trim($value) === '');
        $strings = array_filter(is_array($values) ? $values : [$values], is_string(...));

        return match (true) {
            in_array('required', (array) ($rules[self::PROPERTY] ?? []), true) && $empty($values) => self::SERVER_ONLY_CHECKS['required'],
            self::listShortWithoutEmptyValues($rules, $values) => self::SERVER_ONLY_CHECKS['emptyListValues'],
            array_filter($ruleSets, fn (mixed $rule): bool => $rule instanceof SafeUrl) !== [] => self::SERVER_ONLY_CHECKS['SafeUrl'],
            in_array('uuid', $ruleSets, true) => self::SERVER_ONLY_CHECKS['uuid'],
            array_filter($strings, fn (string $value): bool => str_ends_with($value, "\n")) !== [] => self::SERVER_ONLY_CHECKS['newline'],
            default => null,
        };
    }

    /**
     * Whether STORED_AS_SENT explains the stored properties: an enum rule, with a stored value
     * that only an int-backed enum's rule accepts as well as an int.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<array-key, mixed>  $stored
     */
    private static function intEnumValueStoredAsSent(array $rules, array $stored): bool
    {
        $intEnumRule = fn (string $key): bool => array_filter((array) ($rules[$key] ?? []), fn (mixed $rule): bool => $rule instanceof Enum) !== [];
        // What an int-backed enum's rule accepts besides an int: a numeric string or a boolean.
        $notInt = fn (mixed $value): bool => is_bool($value) || (is_string($value) && is_numeric($value));
        $value = $stored[self::PROPERTY] ?? null;

        return ($intEnumRule(self::PROPERTY) && $notInt($value))
            || ($intEnumRule(self::PROPERTY.'.*') && is_array($value) && array_filter($value, $notInt) !== []);
    }

    /**
     * Whether the payload is a list with empty text, which is left out, leaving fewer values than
     * the list's min, or none under required.
     *
     * @param  array<string, mixed>  $rules
     */
    private static function listShortWithoutEmptyValues(array $rules, mixed $values): bool
    {
        if (! is_array($values)) {
            return false;
        }

        // required rejects an empty list, so it counts as a min of 1.
        $listRules = (array) ($rules[self::PROPERTY] ?? []);
        $mins = array_map(fn (string $rule): int => (int) substr($rule, 4), array_filter($listRules, fn (mixed $rule): bool => is_string($rule) && str_starts_with($rule, 'min:')));
        $min = max([0, ...$mins, ...(in_array('required', $listRules, true) ? [1] : [])]);
        $kept = array_filter($values, fn (mixed $value): bool => ! is_string($value) || trim($value) !== '');

        return count($kept) < $min;
    }

    /**
     * What the server stores for the payload, or null when it rejects it.
     *
     * @param  array<string, mixed>  $rules
     * @return array<array-key, mixed>|null
     */
    private function stored(array $rules, string $json): ?array
    {
        ConfigurableSchema::$rules = $rules;

        try {
            return (new ConfigurableSchema)->validate(json_decode($json, true), self::MAX_BYTES);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $rules
     */
    private function exportedSchema(array $rules): object
    {
        return json_decode(json_encode([...(new RulesToJsonSchema)->convert($rules), '$schema' => self::DRAFT], JSON_THROW_ON_ERROR));
    }

    private function exportAccepts(object $schema, string $json): bool
    {
        $data = json_decode($json);
        $validator = new Validator;
        $validator->validate($data, $schema);

        return $validator->isValid();
    }

    private static function describe(mixed $rule): string
    {
        return is_string($rule) ? $rule : class_basename($rule);
    }

    /**
     * @param  class-string<DefaultSchemaTestCase>  $test
     */
    private static function defaultSchema(string $test): Schema
    {
        $schema = 'Hdruk\\EventAnalytics\\Schemas\\'.substr(class_basename($test), 0, -4);

        return new $schema;
    }
}
