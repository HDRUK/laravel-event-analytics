<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Rules;

use Hdruk\EventAnalytics\Rules\HardenedRule;
use Hdruk\EventAnalytics\Rules\SafeText;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionParameter;

final class SafeTextTest extends HardenedRuleTestCase
{
    private const MAX = 20;

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_max_is_required(): void
    {
        $this->assertFalse((new ReflectionParameter([SafeText::class, '__construct'], 'max'))->isOptional());
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function badMaxima(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    #[DataProvider('badMaxima')]
    public function test_max_must_be_at_least_one(int $max): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SafeText max must be at least 1.');

        new SafeText($max);
    }

    public static function rejectedByPattern(): iterable
    {
        yield 'leading =' => ['=SUM(A1)'];
        yield 'leading +' => ['+1'];
        yield 'leading -' => ['-1'];
        yield 'leading @' => ['@cmd'];
        yield 'leading tab' => ["\tnote"];
        yield 'leading carriage return' => ["\rnote"];
        yield 'less-than sign' => ['a <b> tag'];
        yield 'greater-than sign' => ['a > b'];
    }

    public function test_the_message_names_the_max(): void
    {
        $this->assertSame(
            'The :attribute must be text of at most 20 characters, not starting with = + - @, a tab or a carriage return, and without < or >.',
            self::message('=secret'),
        );
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_a_max_of_one_is_allowed(): void
    {
        $rule = new SafeText(1);

        $this->assertSame(1, $rule->toJsonSchema()['maxLength']);
    }

    public static function accepted(): iterable
    {
        yield 'words' => ['Hello world'];
        yield 'formula characters after the start' => ['1+1=2 - @team'];
        yield 'non-ASCII letters' => ['Café, naïve'];
        yield 'empty' => [''];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected static function rule(): HardenedRule
    {
        return new SafeText(self::MAX);
    }

    protected static function expectedMaxLength(): int
    {
        return self::MAX;
    }

    protected static function expectedPattern(): string
    {
        return '^(?![=+\-@\t\r])[^<>]*$';
    }

    /** In two-byte characters, so the maximum is checked in characters, not bytes. */
    protected static function validValueOfLength(int $length): string
    {
        return str_repeat('é', $length);
    }
}
