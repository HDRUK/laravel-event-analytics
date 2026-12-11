<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Schemas\InternalLinkSchema;
use Hdruk\EventAnalytics\Schemas\Schema;

final class InternalLinkSchemaTest extends DefaultSchemaTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public static function invalidPayloads(): iterable
    {
        yield 'a //host destination' => [['destination_path' => '//evil.example.com', 'source_path' => self::PATH], 'destination_path'];
        yield 'no destination path' => [['source_path' => self::PATH], 'destination_path'];
        yield 'no source path' => [['destination_path' => self::PATH], 'source_path'];
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public static function validPayloads(): iterable
    {
        yield 'two paths' => [['destination_path' => '/datasets/1', 'source_path' => self::PATH]];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected function schema(): Schema
    {
        return new InternalLinkSchema;
    }
}
