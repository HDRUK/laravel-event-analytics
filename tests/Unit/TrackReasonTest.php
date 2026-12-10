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

    public function test_each_reason_belongs_to_one_status(): void
    {
        // A switch or driver stopped the call (Skipped), or the call itself went wrong (Failed).
        $this->assertSame([
            'disabled_globally' => 'Skipped',
            'gate_error' => 'Skipped',
            'disabled_event' => 'Skipped',
            'unknown_event' => 'Failed',
            'invalid_properties' => 'Failed',
            'invalid_subject' => 'Failed',
            'write_error' => 'Failed',
        ], array_combine(
            array_map(fn (TrackReason $reason): string => $reason->value, TrackReason::cases()),
            array_map(fn (TrackReason $reason): string => $reason->status()->name, TrackReason::cases()),
        ));
    }
}
