<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Export;

use Hdruk\EventAnalytics\Enums\ReferralDestination;
use Hdruk\EventAnalytics\Export\RulesToJsonSchema;
use Hdruk\EventAnalytics\Rules\Identifier;
use Hdruk\EventAnalytics\Rules\SafePath;
use Hdruk\EventAnalytics\Rules\SafeText;
use Hdruk\EventAnalytics\Rules\SafeUrl;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\Priority;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\Size;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\UppercaseRule;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RulesToJsonSchemaTest extends TestCase
{
    private const PROPERTY = 'field';

    private const ITEMS = 'field.*';

    private const NO_TYPE_RULE = 'it needs exactly one type rule (string, integer, boolean, list, uuid, Rule::enum or a rule class such as SafePath), and has none';

    private const OTHER = 'it can\'t be expressed in JSON Schema';

    private const URL = 'it accepts javascript: and data: URLs; use SafeUrl';

    private const PATH = 'a property is a name, or name.* for the values of a list; nested properties are outside the subset';

    private const LIMITS = 'max and min take a whole number, at most once each, and only on a string, integer or list';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * Rules outside the subset, each with the rule it names and the reason it gives.
     *
     * @return iterable<string, array{0: mixed, 1: string, 2: string}>
     */
    public static function rulesOutsideTheSubset(): iterable
    {
        yield 'plain url' => [['required', 'url'], 'url', self::URL];
        yield 'url with schemes' => [['url:http,https'], 'url', self::URL];
        yield 'array' => [['array'], 'array', 'objects are outside the subset; use flat properties, or list with field.* rules for a list of values'];
        yield 'numeric' => [['numeric'], 'numeric', 'decimal numbers are outside the subset; use integer (in a smaller unit, such as milliseconds), or a rule class with a decimal pattern if the value must be a decimal'];
        yield 'in' => [['string', 'in:a,b'], 'in', 'use Rule::enum with an enum of the allowed values'];
        yield 'Rule::in' => [['string', Rule::in(['a', 'b'])], 'in', 'use Rule::enum with an enum of the allowed values'];
        yield 'regex' => [['string', 'regex:/^[a-z]+$/'], 'regex', 'use a rule class (a HardenedRule) for a pattern'];
        yield 'exists' => [['string', 'exists:users,id'], 'exists', 'it queries the database, which over HTTP would let a caller probe which records exist'];
        yield 'unique' => [['string', 'unique:users'], 'unique', 'it queries the database, which over HTTP would let a caller probe which records exist'];
        yield 'Rule::enum of an enum without values' => [[Rule::enum(Size::class)], 'Rule::enum', self::OTHER];
        yield 'Rule::enum with only()' => [[Rule::enum(ReferralDestination::class)->only(ReferralDestination::Gateway)], 'Rule::enum', 'only() and except() are outside the subset; use an enum with just the allowed cases'];
        yield 'Rule::enum with except()' => [[Rule::enum(ReferralDestination::class)->except(ReferralDestination::Gateway)], 'Rule::enum', 'only() and except() are outside the subset; use an enum with just the allowed cases'];
        yield 'a closure' => [['string', fn (string $attribute, mixed $value, \Closure $fail) => null], 'Closure', self::OTHER];
        yield 'a product rule object' => [['string', new UppercaseRule], UppercaseRule::class, self::OTHER];
        yield 'sometimes' => [['sometimes', 'string'], 'sometimes', self::OTHER];
        // Laravel's validator throws on these spellings; only int and Int become integer.
        yield 'INT in capitals' => [['INT'], 'int', self::OTHER];
        yield 'BOOL in capitals' => [['BOOL'], 'bool', self::OTHER];
        yield 'email' => [['email'], 'email', self::OTHER];
        yield 'not_in' => [['string', Rule::notIn(['a'])], 'not_in', self::OTHER];
        yield 'max that is not a whole number' => [['string', 'max:ten'], 'max', self::LIMITS];
        yield 'max with a decimal' => [['integer', 'max:1.5'], 'max', self::LIMITS];
        yield 'max with a letter before the digits' => [['string', 'max:a1'], 'max', self::LIMITS];
        yield 'max twice' => [['string', 'max:5', 'max:9'], 'max', self::LIMITS];
        yield 'max on a boolean' => [['boolean', 'max:1'], 'max', self::LIMITS];
        yield 'min on a uuid' => [['uuid', 'min:1'], 'min', self::LIMITS];
        yield 'max on a rule class, which sets its own' => [[new Identifier, 'max:10'], 'max', self::LIMITS];
        yield 'max on Rule::enum, which sets its own' => [[Rule::enum(ReferralDestination::class), 'max:3'], 'max', self::LIMITS];
    }

    #[DataProvider('rulesOutsideTheSubset')]
    public function test_a_rule_outside_the_subset_is_a_problem_naming_the_property_rule_and_reason(mixed $rules, string $rule, string $reason): void
    {
        $this->assertContains(
            ['property' => self::PROPERTY, 'rule' => $rule, 'reason' => $reason],
            $this->converter()->problems([self::PROPERTY => $rules]),
        );
    }

    public function test_pipe_separated_rules_are_checked_one_by_one(): void
    {
        $this->assertSame(
            [['property' => self::PROPERTY, 'rule' => 'url', 'reason' => self::URL]],
            $this->converter()->problems([self::PROPERTY => 'required|string|url']),
        );
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string}>
     */
    public static function typeRuleCounts(): iterable
    {
        yield 'only required' => [['required'], self::NO_TYPE_RULE];
        yield 'only a limit' => [['max:5'], self::NO_TYPE_RULE];
        yield 'nothing' => [[], self::NO_TYPE_RULE];
        yield 'two type rules' => [['string', 'integer'], 'it needs exactly one type rule, and has 2: string, integer'];
        // Each type rule counts, even two of the same kind: both enums would be enforced.
        yield 'two Rule::enum rules' => [[Rule::enum(ReferralDestination::class), Rule::enum(Priority::class)], 'it needs exactly one type rule, and has 2: Rule::enum, Rule::enum'];
        yield 'a type rule and a rule class' => [['string', new SafePath], 'it needs exactly one type rule, and has 2: string, '.SafePath::class];
    }

    #[DataProvider('typeRuleCounts')]
    public function test_a_property_needs_exactly_one_type_rule(mixed $rules, string $reason): void
    {
        $this->assertContains(
            ['property' => self::PROPERTY, 'rule' => null, 'reason' => $reason],
            $this->converter()->problems([self::PROPERTY => $rules]),
        );
    }

    public function test_a_list_without_item_rules_is_a_problem(): void
    {
        $this->assertSame(
            [['property' => self::PROPERTY, 'rule' => 'list', 'reason' => 'everything under it would be stored unchecked; add field.* rules']],
            $this->converter()->problems([self::PROPERTY => ['list']]),
        );
    }

    public function test_item_rules_without_a_list_are_a_problem(): void
    {
        $this->assertSame(
            [['property' => self::ITEMS, 'rule' => null, 'reason' => 'field.* rules need a list rule on '.self::PROPERTY]],
            $this->converter()->problems([self::PROPERTY => ['string'], self::ITEMS => ['string']]),
        );
    }

    public function test_item_rules_without_a_list_are_one_problem_and_not_checked_themselves(): void
    {
        // They are skipped: their own rules only matter once the property is a list.
        $this->assertSame(
            [['property' => self::ITEMS, 'rule' => null, 'reason' => 'field.* rules need a list rule on '.self::PROPERTY]],
            $this->converter()->problems([self::PROPERTY => ['string'], self::ITEMS => ['url']]),
        );
    }

    public function test_item_rules_with_no_rules_for_the_property_are_a_problem(): void
    {
        $this->assertSame(
            [['property' => self::ITEMS, 'rule' => null, 'reason' => 'field.* rules need a list rule on '.self::PROPERTY]],
            $this->converter()->problems([self::ITEMS => ['string']]),
        );
    }

    public function test_a_list_of_lists_is_a_problem(): void
    {
        $this->assertSame(
            [['property' => self::ITEMS, 'rule' => 'list', 'reason' => 'a list\'s values can\'t be lists']],
            $this->converter()->problems([self::PROPERTY => ['list'], self::ITEMS => ['list']]),
        );
    }

    public function test_item_rules_are_checked_like_any_property(): void
    {
        $this->assertSame(
            [['property' => self::ITEMS, 'rule' => 'url', 'reason' => self::URL], ['property' => self::ITEMS, 'rule' => null, 'reason' => self::NO_TYPE_RULE]],
            $this->converter()->problems([self::PROPERTY => ['list'], self::ITEMS => ['url']]),
        );
    }

    /**
     * Properties are flat: a top-level name, or name.* for a list's values.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function pathsOutsideTheSubset(): iterable
    {
        yield 'a named key' => ['field.name'];
        yield 'a named key in a list' => ['field.*.name'];
        yield 'a list in a list' => ['field.*.*'];
        yield 'a bare wildcard' => ['*'];
        yield 'a wildcard at the top' => ['*.name'];
        yield 'an empty part' => ['field..name'];
        yield 'a wildcard inside a name' => ['fi*eld'];
        yield 'a leading dot' => ['.field'];
        yield 'a trailing dot' => ['field.'];
        yield 'a list\'s values with a trailing newline' => ["field.*\n"];
    }

    #[DataProvider('pathsOutsideTheSubset')]
    public function test_a_property_path_outside_the_subset_is_a_problem(string $attribute): void
    {
        $this->assertContains(
            ['property' => $attribute, 'rule' => null, 'reason' => self::PATH],
            $this->converter()->problems([$attribute => ['string']]),
        );
    }

    /**
     * Rules that depend on the data being validated: an export, made with no data, would describe
     * one arbitrary case. They must be rejected before the rules are read, as Laravel's validator
     * resolves them against the data first.
     */
    public function test_a_conditional_rule_is_a_problem(): void
    {
        $this->assertContains(
            ['property' => self::PROPERTY, 'rule' => 'Rule::when', 'reason' => self::OTHER],
            $this->converter()->problems([self::PROPERTY => ['required', Rule::when(true, ['string'], ['integer'])]]),
        );
    }

    public function test_a_rule_built_for_each_value_is_a_problem(): void
    {
        $this->assertContains(
            ['property' => self::ITEMS, 'rule' => 'Rule::forEach', 'reason' => self::OTHER],
            $this->converter()->problems([self::PROPERTY => ['list'], self::ITEMS => Rule::forEach(fn (): array => ['string'])]),
        );
    }

    public function test_every_problem_is_listed_in_property_order(): void
    {
        $problems = $this->converter()->problems([
            'first' => ['url'],
            'second' => ['string'],
            'third.inner' => ['string'],
            'fourth' => ['required', 'array'],
        ]);

        $this->assertSame(['first', 'first', 'third.inner', 'fourth', 'fourth'], array_column($problems, 'property'));
        $this->assertSame(['url', null, null, 'array', null], array_column($problems, 'rule'));
    }

    public function test_converting_rules_with_problems_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The rules are outside the exportable rule subset.');

        $this->converter()->convert([self::PROPERTY => ['url']]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * Each row of the exportable rule subset, with the JSON Schema it gives.
     *
     * @return iterable<string, array{0: mixed, 1: array<string, mixed>}>
     */
    public static function subset(): iterable
    {
        yield 'string' => [['string'], ['type' => 'string']];
        yield 'integer' => [['integer'], ['type' => 'integer']];
        yield 'int, as Laravel spells it too' => [['int'], ['type' => 'integer']];
        yield 'boolean' => [['boolean'], ['type' => 'boolean']];
        yield 'uuid' => [['uuid'], ['type' => 'string', 'format' => 'uuid']];
        yield 'nullable' => [['nullable', 'string'], ['type' => ['string', 'null']]];
        yield 'string max and min' => [['string', 'min:2', 'max:5'], ['type' => 'string', 'minLength' => 2, 'maxLength' => 5]];
        yield 'integer max and min' => [['integer', 'min:-1', 'max:9'], ['type' => 'integer', 'minimum' => -1, 'maximum' => 9]];
        yield 'Rule::enum, string-backed' => [[Rule::enum(ReferralDestination::class)], ['type' => 'string', 'enum' => ['gateway', 'cds']]];
        yield 'Rule::enum, int-backed' => [[Rule::enum(Priority::class)], ['type' => 'integer', 'enum' => [1, 2]]];
        yield 'Rule::enum, nullable' => [['nullable', Rule::enum(Priority::class)], ['type' => ['integer', 'null'], 'enum' => [1, 2, null]]];
        yield 'SafePath' => [[new SafePath], (new SafePath)->toJsonSchema()];
        yield 'SafeUrl' => [[new SafeUrl], (new SafeUrl)->toJsonSchema()];
        yield 'Identifier' => [[new Identifier], (new Identifier)->toJsonSchema()];
        yield 'SafeText' => [[new SafeText(40)], (new SafeText(40))->toJsonSchema()];
        yield 'pipe-separated' => ['string|max:5', ['type' => 'string', 'maxLength' => 5]];
        yield 'an empty rule, skipped as Laravel skips it' => ['string||max:5|', ['type' => 'string', 'maxLength' => 5]];
        yield 'a rule of spaces only, skipped as Laravel skips it' => ['string| |max:5', ['type' => 'string', 'maxLength' => 5]];
        yield 'a space before a rule name, trimmed as Laravel trims it' => ['string| max:5', ['type' => 'string', 'maxLength' => 5]];
        yield 'upper-case rule names, as Laravel accepts' => [['STRING', 'Max:5'], ['type' => 'string', 'maxLength' => 5]];
    }

    #[DataProvider('subset')]
    public function test_each_rule_in_the_subset_converts(mixed $rules, array $expected): void
    {
        $this->assertSame([], $this->converter()->problems([self::PROPERTY => $rules]));
        $this->assertSame(
            ['type' => 'object', 'additionalProperties' => false, 'properties' => [self::PROPERTY => $expected]],
            $this->converter()->convert([self::PROPERTY => $rules]),
        );
    }

    public function test_required_properties_are_listed_in_order(): void
    {
        $schema = $this->converter()->convert(['b' => ['required', 'string'], 'a' => ['string'], 'c' => 'required|integer']);

        $this->assertSame(['b', 'c'], $schema['required']);
        $this->assertSame(['b', 'a', 'c'], array_keys($schema['properties']));
    }

    public function test_a_list_with_item_rules_converts_to_an_array_with_items(): void
    {
        $this->assertSame(
            ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                self::PROPERTY => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => (new Identifier)->toJsonSchema()],
            ], 'required' => [self::PROPERTY]],
            $this->converter()->convert([self::PROPERTY => ['required', 'list', 'min:1', 'max:50'], self::ITEMS => [new Identifier]]),
        );
    }

    public function test_item_rules_may_come_before_the_list_rule(): void
    {
        $this->assertSame(
            ['type' => 'array', 'items' => ['type' => 'integer']],
            $this->converter()->convert([self::ITEMS => ['integer'], self::PROPERTY => ['list']])['properties'][self::PROPERTY],
        );
    }

    public function test_item_rules_may_be_required_or_nullable(): void
    {
        $schema = $this->converter()->convert([self::PROPERTY => ['list'], self::ITEMS => ['required', 'nullable', 'integer']]);

        $this->assertSame(['type' => ['integer', 'null']], $schema['properties'][self::PROPERTY]['items']);
    }

    public function test_a_required_list_value_does_not_make_the_list_required(): void
    {
        $schema = $this->converter()->convert([self::PROPERTY => ['list'], self::ITEMS => ['required', 'string']]);

        $this->assertArrayNotHasKey('required', $schema);
    }

    public function test_no_rules_convert_to_an_object_with_no_properties(): void
    {
        $this->assertSame(
            '{"type":"object","additionalProperties":false,"properties":{}}',
            json_encode($this->converter()->convert([])),
        );
    }

    public function test_a_default_style_schema_converts_exactly(): void
    {
        $this->assertSame(
            '{"type":"object","additionalProperties":false,"properties":{"path":{"type":"string","maxLength":2048,"pattern":"^/(?!/)[A-Za-z0-9\\\\-._~!$&\'()*+,;=:@%/]*$"}},"required":["path"]}',
            json_encode($this->converter()->convert(['path' => ['required', new SafePath]]), JSON_UNESCAPED_SLASHES),
        );
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function converter(): RulesToJsonSchema
    {
        return new RulesToJsonSchema;
    }
}
