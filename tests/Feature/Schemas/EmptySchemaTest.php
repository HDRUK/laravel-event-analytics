<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Export\RulesToJsonSchema;
use Hdruk\EventAnalytics\Schemas\EmptySchema;
use Hdruk\EventAnalytics\Tests\TestCase;

/**
 * Not a DefaultSchemaTestCase: with no rules, no payload is invalid.
 */
final class EmptySchemaTest extends TestCase
{
    private const MAX_BYTES = 2000;

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_it_has_no_rules(): void
    {
        $this->assertSame([], (new EmptySchema)->rules());
    }

    public function test_it_stores_nothing_that_is_sent(): void
    {
        $this->assertSame([], (new EmptySchema)->validate(['anything' => 'x', 'nested' => ['y']], self::MAX_BYTES));
    }

    public function test_it_exports_an_object_with_no_properties(): void
    {
        $this->assertSame(
            '{"type":"object","additionalProperties":false,"properties":{}}',
            json_encode((new RulesToJsonSchema)->convert((new EmptySchema)->rules())),
        );
    }
}
