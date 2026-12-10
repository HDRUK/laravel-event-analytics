<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Schemas\SearchFilteredSchema;

final class SearchFilteredSchemaTest extends DefaultSchemaTestCase
{
    private const MAX_KEYS = 50;

    // ── Failure and regression tests ─────────────────────────────────────────

    public static function invalidPayloads(): iterable
    {
        yield 'no filter keys' => [[], 'filter_keys'];
        yield 'an object instead of a list' => [['filter_keys' => ['a' => 'b']], 'filter_keys'];
        yield 'more than 50 keys' => [['filter_keys' => array_fill(0, self::MAX_KEYS + 1, 'k')], 'filter_keys'];
        // Laravel skips a rule that is not required for an empty string, so the items need required.
        yield 'an empty key' => [['filter_keys' => ['', 'ok']], 'filter_keys.0'];
        yield 'a key with a space' => [['filter_keys' => ['ok', 'not ok']], 'filter_keys.1'];
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public static function validPayloads(): iterable
    {
        yield 'filter keys' => [['filter_keys' => ['publisher', 'data_type']]];
        yield '50 keys' => [['filter_keys' => array_fill(0, self::MAX_KEYS, 'k')]];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected function schema(): Schema
    {
        return new SearchFilteredSchema;
    }
}
