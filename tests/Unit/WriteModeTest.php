<?php

namespace Hdruk\EventAnalytics\Tests\Unit;

use Hdruk\EventAnalytics\Enums\WriteMode;
use PHPUnit\Framework\TestCase;

final class WriteModeTest extends TestCase
{
    public function test_the_backing_values_are_exactly_the_documented_write_modes(): void
    {
        // Products may build a write mode from env with WriteMode::from(), so the backing values
        // are public: changing, adding or removing one changes the public API.
        $this->assertSame(
            ['Sync' => 'sync', 'Defer' => 'defer', 'Queue' => 'queue'],
            array_column(array_map(
                fn (WriteMode $mode) => ['name' => $mode->name, 'value' => $mode->value],
                WriteMode::cases(),
            ), 'value', 'name'),
        );
    }
}
