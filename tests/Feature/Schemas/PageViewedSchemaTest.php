<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Schemas\PageViewedSchema;
use Hdruk\EventAnalytics\Schemas\Schema;

final class PageViewedSchemaTest extends DefaultSchemaTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public static function invalidPayloads(): iterable
    {
        yield 'no path' => [[], 'path'];
        yield 'a query string' => [['path' => '/search?q=x'], 'path'];
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public static function validPayloads(): iterable
    {
        yield 'a path' => [['path' => self::PATH]];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected function schema(): Schema
    {
        return new PageViewedSchema;
    }
}
