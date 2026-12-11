<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Gates;

use Hdruk\EventAnalytics\Gates\PennantTrackingGate;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tests\TestCase;
use Laravel\Pennant\Feature;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class PennantTrackingGateTest extends TestCase
{
    private const TRACKING_FLAG = 'product-tracking';

    private const ATTRIBUTION_FLAG = 'product-attribution';

    protected const USES_PENNANT = true;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $config = self::stub();
        $config['global']['driver'] = PennantTrackingGate::class;
        $config['global']['pennant'] = ['tracking_flag' => self::TRACKING_FLAG, 'attribution_flag' => self::ATTRIBUTION_FLAG];
        $this->publish($config, $app);
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: 'trackingEnabled'|'attributionEnabled', 1: string, 2: string}>
     */
    public static function switches(): iterable
    {
        yield 'tracking' => ['trackingEnabled', self::TRACKING_FLAG, 'global.pennant.tracking_flag'];
        yield 'attribution' => ['attributionEnabled', self::ATTRIBUTION_FLAG, 'global.pennant.attribution_flag'];
    }

    /**
     * @param  'trackingEnabled'|'attributionEnabled'  $switch
     */
    #[DataProvider('switches')]
    public function test_a_flag_neither_defined_nor_stored_is_a_driver_error_naming_its_config_key(string $switch, string $flag, string $configKey): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The Pennant flag named in $configKey is neither defined in code nor stored.");

        (new PennantTrackingGate)->$switch();
    }

    /**
     * @param  'trackingEnabled'|'attributionEnabled'  $switch
     */
    #[DataProvider('switches')]
    public function test_an_unknown_flag_is_still_a_driver_error_once_pennant_has_cached_it(string $switch, string $flag, string $configKey): void
    {
        // Pennant caches an unknown flag as false and fires its event only on the first lookup,
        // so a second track call in the same request must not read it as "switched off".
        $this->assertSame(2, $this->driverErrors(fn () => (new PennantTrackingGate)->$switch(), times: 2));
    }

    public function test_an_unknown_flag_is_not_remembered_into_the_next_request_or_job(): void
    {
        $this->assertSame(1, $this->driverErrors(fn () => (new PennantTrackingGate)->trackingEnabled()));

        // What Octane does between requests and the queue worker between jobs: Pennant flushes
        // its cache and the container forgets its scoped instances.
        Feature::flushCache();
        $this->app->forgetScopedInstances();
        Feature::define(self::TRACKING_FLAG, true);

        $this->assertTrue((new PennantTrackingGate)->trackingEnabled());
    }

    public function test_an_unknown_flag_is_a_driver_error_in_an_octane_request_sandbox(): void
    {
        $this->sandbox();

        $this->assertSame(1, $this->driverErrors(fn () => (new PennantTrackingGate)->trackingEnabled()));
    }

    public function test_the_same_flag_unknown_in_another_scope_does_not_make_the_gate_fail(): void
    {
        // The gate reads the null scope only: a lookup the host makes for a user is not its concern.
        Feature::for(null)->activate(self::TRACKING_FLAG);
        Feature::for(new User)->active(self::TRACKING_FLAG);

        $this->assertTrue((new PennantTrackingGate)->trackingEnabled());
    }

    public function test_an_unknown_flag_of_the_host_does_not_make_the_gate_fail(): void
    {
        Feature::define(self::TRACKING_FLAG, true);
        Feature::for(null)->active('a-host-flag-nobody-defined');

        $this->assertTrue((new PennantTrackingGate)->trackingEnabled());
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    #[DataProvider('switchCombinations')]
    public function test_the_switches_are_the_configured_flags_defined_in_code(bool $tracking, bool $attribution): void
    {
        Feature::define(self::TRACKING_FLAG, $tracking);
        Feature::define(self::ATTRIBUTION_FLAG, $attribution);

        $gate = new PennantTrackingGate;

        $this->assertSame($tracking, $gate->trackingEnabled());
        $this->assertSame($attribution, $gate->attributionEnabled());
    }

    #[DataProvider('switchCombinations')]
    public function test_the_switches_are_the_configured_flags_stored_in_the_null_scope(bool $tracking, bool $attribution): void
    {
        // A seeded flag, with no definition in code.
        Feature::for(null)->activate(self::TRACKING_FLAG, $tracking);
        Feature::for(null)->activate(self::ATTRIBUTION_FLAG, $attribution);

        $gate = new PennantTrackingGate;

        $this->assertSame($tracking, $gate->trackingEnabled());
        $this->assertSame($attribution, $gate->attributionEnabled());
    }

    /**
     * Runs a gate call, and counts the driver errors it throws.
     */
    private function driverErrors(callable $call, int $times = 1): int
    {
        $errors = 0;
        for ($i = 0; $i < $times; $i++) {
            try {
                $call();
            } catch (RuntimeException) {
                $errors++;
            }
        }

        return $errors;
    }
}
