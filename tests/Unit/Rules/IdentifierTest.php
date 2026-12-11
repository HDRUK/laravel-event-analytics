<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Rules;

use Hdruk\EventAnalytics\Rules\HardenedRule;
use Hdruk\EventAnalytics\Rules\Identifier;

final class IdentifierTest extends HardenedRuleTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public static function rejectedByPattern(): iterable
    {
        yield 'upper case' => ['Filter'];
        yield 'space' => ['filter key'];
        yield 'less-than sign' => ['<script>'];
        yield 'hyphen' => ['filter-key'];
        yield 'dot' => ['filter.key'];
        yield 'non-ASCII letter' => ['filtré'];
        yield 'trailing newline' => ["filter\n"];
        yield 'empty' => [''];
    }

    public function test_the_message_never_contains_the_value(): void
    {
        $this->assertSame('The :attribute must be 1 to 64 lowercase letters, digits or underscores.', self::message('<secret>'));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public static function accepted(): iterable
    {
        yield 'one letter' => ['a'];
        yield 'letters, digits and underscores' => ['filter_key_2'];
        yield 'digits only' => ['2024'];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected static function rule(): HardenedRule
    {
        return new Identifier;
    }

    protected static function expectedMaxLength(): int
    {
        return 64;
    }

    protected static function expectedPattern(): string
    {
        return '^[a-z0-9_]+$';
    }

    protected static function validValueOfLength(int $length): string
    {
        return str_repeat('a', $length);
    }
}
