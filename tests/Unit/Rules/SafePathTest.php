<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Rules;

use Hdruk\EventAnalytics\Rules\HardenedRule;
use Hdruk\EventAnalytics\Rules\SafePath;

final class SafePathTest extends HardenedRuleTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public static function rejectedByPattern(): iterable
    {
        yield 'protocol-relative //host' => ['//evil.example.com/path'];
        yield 'query string' => ['/search?q=term'];
        yield 'fragment' => ['/about#team'];
        yield 'space' => ['/about us'];
        yield 'relative path' => ['about'];
        yield 'empty' => [''];
        yield 'less-than sign' => ['/<script>'];
        yield 'double quote' => ['/"quoted"'];
        yield 'backslash' => ['/a\\b'];
        yield 'trailing newline' => ["/about\n"];
        yield 'full URL' => ['https://example.org/about'];
        yield 'non-ASCII letter' => ['/café'];
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public static function accepted(): iterable
    {
        yield 'the root' => ['/'];
        yield 'a page' => ['/about'];
        yield 'nested, with digits' => ['/datasets/1/versions/2'];
        yield 'every allowed punctuation mark' => ["/a-b._~!$&'()*+,;=:@%20/"];
        yield 'trailing slash' => ['/datasets/'];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected static function rule(): HardenedRule
    {
        return new SafePath;
    }

    protected static function expectedMaxLength(): int
    {
        return 2048;
    }

    protected static function expectedPattern(): string
    {
        return "^/(?!/)[A-Za-z0-9\\-._~!$&'()*+,;=:@%/]*$";
    }

    protected static function validValueOfLength(int $length): string
    {
        return '/'.str_repeat('a', $length - 1);
    }
}
