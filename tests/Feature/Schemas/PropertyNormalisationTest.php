<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Rules\Identifier;
use Hdruk\EventAnalytics\Rules\SafePath;
use Hdruk\EventAnalytics\Rules\SafeText;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ConfigurableSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\Priority;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ProductDestination;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Validation stays as lenient as Laravel's, but what is stored is normalised: each value takes its
 * type rule's type (integer and boolean), and empty text is left out.
 */
final class PropertyNormalisationTest extends TestCase
{
    private const MAX_BYTES = 2000;

    private const NAME = 'value';

    protected function tearDown(): void
    {
        ConfigurableSchema::reset();

        parent::tearDown();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: mixed, 1: mixed, 2: mixed}>
     */
    public static function convertedValues(): iterable
    {
        yield 'integer from a numeric string' => [['integer'], '5', 5];
        yield 'integer from a signed string' => [['integer'], '+5', 5];
        yield 'integer from a string with surrounding whitespace' => [['integer'], ' 5 ', 5];
        yield 'integer from a whole float' => [['integer'], 5.0, 5];
        yield 'integer from true' => [['integer'], true, 1];
        yield 'integer alias int' => [['int'], '-3', -3];
        yield 'integer written as a rule string' => ['nullable|integer|min:0', '7', 7];
        yield 'boolean from 1' => [['boolean'], 1, true];
        yield 'boolean from 0' => [['boolean'], 0, false];
        yield 'boolean from "1"' => [['boolean'], '1', true];
        yield 'boolean from "0"' => [['boolean'], '0', false];
        yield 'boolean alias bool' => [['bool'], '1', true];
    }

    #[DataProvider('convertedValues')]
    public function test_a_value_is_stored_as_its_type_rule_type(mixed $rules, mixed $sent, mixed $stored): void
    {
        $this->assertSame([self::NAME => $stored], $this->validate([self::NAME => $rules], [self::NAME => $sent]));
    }

    /**
     * @return iterable<string, array{0: list<mixed>}>
     */
    public static function everyKindOfRule(): iterable
    {
        yield 'string' => [['string']];
        yield 'SafeText, which accepts empty text' => [[new SafeText(10)]];
        yield 'integer' => [['integer']];
        yield 'boolean' => [['boolean']];
        yield 'uuid' => [['uuid']];
        yield 'list' => [['list']];
        yield 'int-backed enum' => [[Rule::enum(Priority::class)]];
        yield 'string-backed enum' => [[Rule::enum(ProductDestination::class)]];
        yield 'SafePath' => [[new SafePath]];
        yield 'Identifier' => [[new Identifier]];
        yield 'a rule outside the converted types' => [['numeric']];
    }

    /**
     * @param  list<mixed>  $rules
     */
    #[DataProvider('everyKindOfRule')]
    public function test_empty_text_on_an_optional_property_is_left_out(array $rules): void
    {
        // Laravel runs no rule but required on empty or whitespace-only text, so it passes as
        // sent; it is then left out, as if never sent, whether or not the rules allow null.
        $this->assertSame([], $this->validate([self::NAME => $rules], [self::NAME => '']));
        $this->assertSame([], $this->validate([self::NAME => $rules], [self::NAME => "  \t"]));
        $this->assertSame([], $this->validate([self::NAME => ['nullable', ...$rules]], [self::NAME => '']));
    }

    /**
     * @param  list<mixed>  $rules
     */
    #[DataProvider('everyKindOfRule')]
    public function test_empty_text_on_a_required_property_is_rejected(array $rules): void
    {
        $this->assertRejectedOn([self::NAME], [self::NAME => ['required', 'nullable', ...$rules]], [self::NAME => '']);
    }

    public function test_every_property_is_normalised_after_an_empty_one(): void
    {
        $this->assertSame(
            ['count' => 5],
            $this->validate(['note' => ['string'], 'count' => ['integer']], ['note' => '', 'count' => '5']),
        );
    }

    public function test_empty_list_values_are_left_out_and_the_others_converted(): void
    {
        $this->assertSame(
            [self::NAME => [5, 7]],
            $this->validate([self::NAME => ['list'], self::NAME.'.*' => ['integer']], [self::NAME => ['5', ' ', 7]]),
        );
        $this->assertSame(
            [self::NAME => [5, 7]],
            $this->validate([self::NAME => ['list'], self::NAME.'.*' => ['nullable', 'integer']], [self::NAME => ['5', '', 7]]),
        );
    }

    public function test_a_map_keeps_its_keys_when_an_empty_value_is_left_out(): void
    {
        // A server schema may pair array with name.* rules; only a list is renumbered.
        $this->assertSame(
            [self::NAME => ['b' => 2]],
            $this->validate([self::NAME => ['array'], self::NAME.'.*' => ['integer']], [self::NAME => ['a' => '', 'b' => '2']]),
        );
    }

    public function test_a_value_changed_by_its_conversion_is_validated_again(): void
    {
        // "007" passes digits:3 as sent; stored as 7, it wouldn't.
        $this->assertRejectedOn([self::NAME], [self::NAME => ['integer', 'digits:3']], [self::NAME => '007']);
    }

    public function test_empty_list_values_are_rejected_when_the_values_are_required(): void
    {
        $this->assertRejectedOn([self::NAME.'.1'], [self::NAME => ['list'], self::NAME.'.*' => ['required', 'string']], [self::NAME => ['a', '']]);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: list<string>}>
     */
    public static function listsTooShortWithoutTheirEmptyValues(): iterable
    {
        yield 'min:2, one value and empty text' => [['list', 'min:2'], ['a', '']];
        yield 'required, only empty text' => [['required', 'list'], ['', ' ']];
    }

    /**
     * @param  list<string>  $listRules
     * @param  list<string>  $values
     */
    #[DataProvider('listsTooShortWithoutTheirEmptyValues')]
    public function test_a_list_too_short_once_its_empty_values_are_left_out_is_rejected(array $listRules, array $values): void
    {
        // min and required counted the empty values; the second validation counts what is stored.
        $this->assertRejectedOn([self::NAME], [self::NAME => $listRules, self::NAME.'.*' => ['string']], [self::NAME => $values]);
    }

    public function test_the_size_limit_measures_the_normalised_properties(): void
    {
        // {"value":12345} is 15 bytes; {"value":"12345"}, as sent, is 17.
        $this->assertSame([self::NAME => 12345], $this->validate([self::NAME => ['integer']], [self::NAME => '12345'], maxBytes: 15));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: mixed, 1: mixed}>
     */
    public static function unchangedValues(): iterable
    {
        yield 'an integer' => [['integer'], 5];
        yield 'a boolean' => [['boolean'], false];
        yield 'null on a nullable integer' => [['nullable', 'integer'], null];
        yield 'a string-backed enum value' => [[Rule::enum(ProductDestination::class)], 'portal'];
        yield 'a numeric string under string' => [['string'], '5'];
        yield 'a numeric string under a rule outside the converted types' => [['numeric'], '5.5'];
        yield 'an int-backed enum value sent as a string' => [[Rule::enum(Priority::class)], '2'];
        yield 'an enum case, which is stored as its backing value when encoded' => [[Rule::enum(Priority::class)], Priority::High];
    }

    #[DataProvider('unchangedValues')]
    public function test_other_values_are_stored_as_sent(mixed $rules, mixed $value): void
    {
        $this->assertSame([self::NAME => $value], $this->validate([self::NAME => $rules], [self::NAME => $value]));
    }

    public function test_nested_properties_are_stored_as_sent(): void
    {
        // Only top-level properties and list values (name.*) are normalised.
        $this->assertSame(
            ['meta' => ['count' => '5']],
            $this->validate(['meta' => ['array'], 'meta.count' => ['integer']], ['meta' => ['count' => '5']]),
        );
    }

    /**
     * @param  list<string>  $keys  the keys the errors must be on
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $properties
     */
    private function assertRejectedOn(array $keys, array $rules, array $properties): void
    {
        try {
            $this->validate($rules, $properties);
            $this->fail('The properties were accepted.');
        } catch (ValidationException $e) {
            $this->assertSame($keys, array_keys($e->errors()));
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $properties
     * @return array<array-key, mixed>
     */
    private function validate(array $rules, array $properties, int $maxBytes = self::MAX_BYTES): array
    {
        ConfigurableSchema::$rules = $rules;

        return $this->schema()->validate($properties, $maxBytes);
    }

    private function schema(): Schema
    {
        return new ConfigurableSchema;
    }
}
