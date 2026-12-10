<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Rules;

use Hdruk\EventAnalytics\Rules\HardenedRule;
use Hdruk\EventAnalytics\Rules\SafeUrl;
use PHPUnit\Framework\Attributes\DataProvider;

final class SafeUrlTest extends HardenedRuleTestCase
{
    private const ORIGIN = 'https://example.org';

    // ── Failure and regression tests ─────────────────────────────────────────

    public static function rejectedByPattern(): iterable
    {
        yield 'javascript: scheme' => ['javascript:alert(1)'];
        yield 'data: scheme' => ['data:text/html,hello'];
        yield 'ftp: scheme' => ['ftp://example.org/file'];
        yield 'upper-case scheme' => ['HTTPS://example.org'];
        yield 'protocol-relative' => ['//example.org'];
        yield 'path only' => ['/about'];
        yield 'empty' => [''];
        yield 'space' => [self::ORIGIN.'/a b'];
        yield 'less-than sign' => [self::ORIGIN.'/<script>'];
        yield 'double quote' => [self::ORIGIN.'/"quoted"'];
        yield 'trailing newline' => [self::ORIGIN."\n"];
    }

    /**
     * Checks a JSON Schema pattern can't express: the server is the authority on these.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function rejectedOnlyByTheServer(): iterable
    {
        yield 'username and password' => ['https://user:pass@example.org'];
        yield 'username only' => ['https://user@example.org/path'];
        yield 'no host' => ['https://'];
    }

    #[DataProvider('rejectedOnlyByTheServer')]
    public function test_it_rejects_what_the_exported_pattern_cannot_express(string $value): void
    {
        $this->assertFalse(self::passes($value));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public static function accepted(): iterable
    {
        yield 'https origin' => [self::ORIGIN];
        yield 'http, with path, query and fragment' => ['http://example.org/dataset/1?tab=2#files'];
        yield 'a query with several parameters' => [self::ORIGIN.'/search?q=cancer&page=2&sort=date_desc'];
        // <, > and " can't appear raw in a URL; browsers send them percent-encoded, which passes.
        yield 'percent-encoded <, > and " in the query' => [self::ORIGIN.'/search?q=%3Cb%3E%22x%22'];
        yield 'an @ in the path' => [self::ORIGIN.'/people/@someone'];
        yield 'an @ in the query' => [self::ORIGIN.'/share?to=a@example.org'];
        yield 'a port' => ['https://example.org:8443/path'];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected static function rule(): HardenedRule
    {
        return new SafeUrl;
    }

    protected static function expectedMaxLength(): int
    {
        return 2048;
    }

    protected static function expectedPattern(): string
    {
        return '^https?://[^\s<>"]+$';
    }

    protected static function validValueOfLength(int $length): string
    {
        return self::ORIGIN.'/'.str_repeat('a', $length - strlen(self::ORIGIN) - 1);
    }
}
