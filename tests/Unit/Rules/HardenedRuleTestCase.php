<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Rules;

use Hdruk\EventAnalytics\Rules\HardenedRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tests every hardened rule shares: the rule and its exported pattern reject and accept the
 * same values, values that aren't short, valid strings are rejected, and the export carries the
 * limits the rule enforces. Each rule's test supplies the rule, what it should export, and its
 * values; tests only one rule needs stay in that rule's test.
 */
abstract class HardenedRuleTestCase extends TestCase
{
    abstract protected static function rule(): HardenedRule;

    abstract protected static function expectedMaxLength(): int;

    abstract protected static function expectedPattern(): string;

    /** A value the rule accepts, exactly this many characters long. */
    abstract protected static function validValueOfLength(int $length): string;

    /**
     * Values the pattern rejects, so the rule and the exported pattern both reject them.
     *
     * @return iterable<string, array{0: string}>
     */
    abstract public static function rejectedByPattern(): iterable;

    /**
     * Values the rule and the exported pattern both accept.
     *
     * @return iterable<string, array{0: string}>
     */
    abstract public static function accepted(): iterable;

    // ── Failure and regression tests ─────────────────────────────────────────

    #[DataProvider('rejectedByPattern')]
    public function test_it_rejects(string $value): void
    {
        $this->assertFalse(static::passes($value));
    }

    #[DataProvider('rejectedByPattern')]
    public function test_the_exported_pattern_rejects_what_the_rule_rejects(string $value): void
    {
        $this->assertSame(0, preg_match(static::exportedPattern(), $value));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function notShortValidStrings(): iterable
    {
        yield 'one character over the maximum' => [static::validValueOfLength(static::expectedMaxLength() + 1)];
        // Two bytes that aren't valid UTF-8, at the maximum length, so only the encoding fails.
        yield 'invalid UTF-8' => [static::validValueOfLength(static::expectedMaxLength() - 2)."\xC3\x28"];
        yield 'integer' => [7];
        yield 'array' => [[static::validValueOfLength(static::expectedMaxLength())]];
        yield 'null' => [null];
    }

    #[DataProvider('notShortValidStrings')]
    public function test_it_rejects_values_that_are_not_short_valid_strings(mixed $value): void
    {
        $this->assertFalse(static::passes($value));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    #[DataProvider('accepted')]
    public function test_it_accepts(string $value): void
    {
        $this->assertTrue(static::passes($value));
        $this->assertSame(1, preg_match(static::exportedPattern(), $value));
    }

    public function test_it_accepts_a_value_of_exactly_the_maximum_length(): void
    {
        $value = static::validValueOfLength(static::expectedMaxLength());

        $this->assertTrue(static::passes($value));
        $this->assertSame(1, preg_match(static::exportedPattern(), $value));
    }

    public function test_it_exports_the_limits_it_enforces(): void
    {
        $this->assertSame(
            ['type' => 'string', 'maxLength' => static::expectedMaxLength(), 'pattern' => static::expectedPattern()],
            static::rule()->toJsonSchema(),
        );
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected static function passes(mixed $value): bool
    {
        $passed = true;
        static::rule()->validate('value', $value, function () use (&$passed): void {
            $passed = false;
        });

        return $passed;
    }

    /** The message the rule fails with for the value, or '' when it passes. */
    protected static function message(mixed $value): string
    {
        $message = '';
        static::rule()->validate('value', $value, function (string $text) use (&$message): void {
            $message = $text;
        });

        return $message;
    }

    /** The exported pattern as PCRE, with D so that $ matches only at the end, as in JavaScript. */
    protected static function exportedPattern(): string
    {
        return '/'.str_replace('/', '\/', static::rule()->toJsonSchema()['pattern']).'/Du';
    }
}
