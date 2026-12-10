<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Gates;

use Hdruk\EventAnalytics\Gates\ConfigTrackingGate;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConfigTrackingGateTest extends TestCase
{
    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: bool, 1: bool}>
     */
    public static function switchValues(): iterable
    {
        yield 'both on' => [true, true];
        yield 'tracking on, attribution off' => [true, false];
        yield 'tracking off, attribution on' => [false, true];
        yield 'both off' => [false, false];
    }

    #[DataProvider('switchValues')]
    public function test_the_switches_are_the_configured_values(bool $tracking, bool $attribution): void
    {
        $config = self::stub();
        $config['global']['tracking_enabled'] = $tracking;
        $config['global']['attribution_enabled'] = $attribution;
        $this->publish($config);

        $gate = new ConfigTrackingGate;

        $this->assertSame($tracking, $gate->trackingEnabled());
        $this->assertSame($attribution, $gate->attributionEnabled());
    }

    public function test_missing_switches_take_their_default_of_on(): void
    {
        $this->publish(Arr::except(self::stub(), ['global.tracking_enabled', 'global.attribution_enabled']));

        $gate = new ConfigTrackingGate;

        $this->assertTrue($gate->trackingEnabled());
        $this->assertTrue($gate->attributionEnabled());
    }
}
