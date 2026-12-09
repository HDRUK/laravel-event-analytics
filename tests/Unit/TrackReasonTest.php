<?php

namespace Hdruk\EventAnalytics\Tests\Unit;

use Hdruk\EventAnalytics\Enums\TrackReason;
use PHPUnit\Framework\TestCase;

final class TrackReasonTest extends TestCase
{
    public function test_the_backing_values_are_exactly_the_documented_reasons(): void
    {
        // Backing values are written to logs and compared by products: changing, adding or
        // removing one changes the public API.
        $this->assertSame([
            'DisabledGlobally' => 'disabled_globally',
            'GateError' => 'gate_error',
            'DisabledEvent' => 'disabled_event',
            'UnknownEvent' => 'unknown_event',
            'InvalidProperties' => 'invalid_properties',
            'InvalidSubject' => 'invalid_subject',
            'WriteError' => 'write_error',
        ], array_column(array_map(
            fn (TrackReason $reason) => ['name' => $reason->name, 'value' => $reason->value],
            TrackReason::cases(),
        ), 'value', 'name'));
    }
}
