<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Settings;

use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Settings\EventSettings;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\FixtureSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventSettingsTest extends TestCase
{
    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * Every override (on, off or none) against every registry value.
     *
     * @return iterable<string, array{0: ?bool, 1: bool, 2: bool}>
     */
    public static function precedence(): iterable
    {
        foreach ([true, false, null] as $override) {
            foreach ([true, false] as $registry) {
                yield 'override '.json_encode($override).', registry '.json_encode($registry) => [$override, $registry, $override ?? $registry];
            }
        }
    }

    #[DataProvider('precedence')]
    public function test_enabled_is_the_override_if_set_else_the_registrys(?bool $override, bool $registry, bool $effective): void
    {
        $definition = new EventDefinition('pages.viewed', FixtureSchema::class, enabled: $registry, trackCauser: ! $registry);

        $this->assertSame($effective, (new EventSettings($override, null))->enabledFor($definition));
    }

    #[DataProvider('precedence')]
    public function test_track_causer_is_the_override_if_set_else_the_registrys(?bool $override, bool $registry, bool $effective): void
    {
        $definition = new EventDefinition('pages.viewed', FixtureSchema::class, enabled: ! $registry, trackCauser: $registry);

        $this->assertSame($effective, (new EventSettings(null, $override))->trackCauserFor($definition));
    }
}
