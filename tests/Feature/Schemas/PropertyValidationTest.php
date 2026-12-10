<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ConfigurableSchema;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Validation\ValidationException;

/**
 * Validating an event's properties against its schema when the event is tracked
 * (Schema::validate()): Laravel validation, then the size limit. The schema definitions themselves
 * are checked once, by config validation: see SchemaConfigValidationTest.
 */
final class PropertyValidationTest extends TestCase
{
    private const MAX_BYTES = 2000;

    private const NAME = 'name';

    private const TOO_LARGE = 'The properties must be 2000 bytes or less when encoded as JSON.';

    protected function tearDown(): void
    {
        ConfigurableSchema::reset();

        parent::tearDown();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_unknown_property_keys_are_stripped(): void
    {
        ConfigurableSchema::$rules = [self::NAME => ['required', 'string']];

        $this->assertSame(
            [self::NAME => 'x'],
            $this->schema()->validate([self::NAME => 'x', 'unknown' => 'y', 'nested' => ['z']], self::MAX_BYTES),
        );
    }

    public function test_a_list_sent_as_the_properties_stores_nothing(): void
    {
        // The properties are an object: a list's values have no names, so no rule matches them.
        ConfigurableSchema::$rules = [self::NAME => ['string']];

        $this->assertSame([], $this->schema()->validate([[], []], self::MAX_BYTES));
    }

    public function test_invalid_properties_throw_on_their_key(): void
    {
        ConfigurableSchema::$rules = [self::NAME => ['required', 'string']];

        $this->assertSame([self::NAME], array_keys($this->errors([self::NAME => 7])));
    }

    public function test_properties_over_the_size_limit_are_rejected_on_the_properties_key(): void
    {
        ConfigurableSchema::$rules = [self::NAME => ['string']];

        $this->assertSame(
            ['properties' => [self::TOO_LARGE]],
            $this->errors([self::NAME => str_repeat('a', self::MAX_BYTES)]),
        );
    }

    public function test_the_size_is_of_the_encoded_json_not_the_characters(): void
    {
        ConfigurableSchema::$rules = [self::NAME => ['string']];

        // The size is measured as stored, where é is escaped to six bytes: 333 of them (1,998 bytes,
        // plus 11 for {"name":""}) are over the limit, though they are only 333 characters.
        $this->assertSame(['properties' => [self::TOO_LARGE]], $this->errors([self::NAME => str_repeat('é', 333)]));
    }

    public function test_one_byte_over_the_limit_is_rejected(): void
    {
        ConfigurableSchema::$rules = [self::NAME => ['string']];

        $this->assertSame(['properties' => [self::TOO_LARGE]], $this->errors([self::NAME => self::fill(self::MAX_BYTES + 1)]));
    }

    public function test_custom_messages_are_used(): void
    {
        ConfigurableSchema::$rules = [self::NAME => ['required']];
        ConfigurableSchema::$messages = [self::NAME.'.required' => 'Name, please.'];

        $this->assertSame([self::NAME => ['Name, please.']], $this->errors([]));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_properties_exactly_at_the_limit_are_accepted(): void
    {
        ConfigurableSchema::$rules = [self::NAME => ['string']];
        $properties = [self::NAME => self::fill(self::MAX_BYTES)];

        $this->assertSame($properties, $this->schema()->validate($properties, self::MAX_BYTES));
    }

    public function test_the_size_is_checked_after_unknown_keys_are_stripped(): void
    {
        ConfigurableSchema::$rules = [self::NAME => ['string']];

        $this->assertSame(
            [self::NAME => 'x'],
            $this->schema()->validate([self::NAME => 'x', 'unknown' => str_repeat('a', self::MAX_BYTES)], self::MAX_BYTES),
        );
    }

    public function test_a_list_keeps_its_values_in_the_order_sent(): void
    {
        ConfigurableSchema::$rules = ['tags' => ['list'], 'tags.*' => ['nullable', 'string']];
        $properties = ['tags' => ['c', null, 'a', 'b']];

        $this->assertSame($properties, $this->schema()->validate($properties, self::MAX_BYTES));
    }

    public function test_no_rules_give_empty_properties(): void
    {
        $this->assertSame([], $this->schema()->validate(['anything' => 'x'], self::MAX_BYTES));
    }

    public function test_an_array_rule_without_item_rules_keeps_everything_under_it(): void
    {
        // Allowed only on server schemas: server code is trusted (e.g. an update's before and after).
        ConfigurableSchema::$rules = ['before' => ['array']];
        $properties = ['before' => ['name' => 'Old', 'tags' => ['a', 'b'], 'meta' => ['x' => 1]]];

        $this->assertSame($properties, $this->schema()->validate($properties, self::MAX_BYTES));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function schema(): ConfigurableSchema
    {
        return new ConfigurableSchema;
    }

    /**
     * A value that makes {"name":"…"} exactly $bytes long.
     *
     * @return non-empty-string
     */
    private static function fill(int $bytes): string
    {
        return str_repeat('a', $bytes - strlen('{"name":""}'));
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, list<string>>
     */
    private function errors(array $properties): array
    {
        try {
            $this->schema()->validate($properties, self::MAX_BYTES);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('Expected a ValidationException.');
    }
}
