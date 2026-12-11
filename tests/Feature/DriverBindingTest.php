<?php

namespace Hdruk\EventAnalytics\Tests\Feature;

use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Gates\ConfigTrackingGate;
use Hdruk\EventAnalytics\Gates\PennantTrackingGate;
use Hdruk\EventAnalytics\Settings\ConfigEventSettingsRepository;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomPennantGate;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomSettingsRepository;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomTrackingGate;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;

final class DriverBindingTest extends TestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: class-string}>
     */
    public static function contracts(): iterable
    {
        yield 'TrackingGate' => [TrackingGate::class];
        yield 'EventSettingsRepository' => [EventSettingsRepository::class];
    }

    /**
     * @param  class-string  $contract
     */
    #[DataProvider('contracts')]
    public function test_resolving_a_driver_without_a_published_config_throws_naming_vendor_publish(string $contract): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('vendor:publish');

        $this->app->make($contract);
    }

    /**
     * @param  class-string  $contract
     */
    #[DataProvider('contracts')]
    public function test_resolving_a_driver_with_an_invalid_config_throws(string $contract): void
    {
        $config = self::stub();
        $config['write_mode'] = 'sync';
        $this->publish($config);

        $this->expectException(InvalidConfigException::class);

        $this->app->make($contract);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string, 1: class-string, 2: class-string}>
     */
    public static function drivers(): iterable
    {
        yield 'ConfigTrackingGate' => ['global.driver', TrackingGate::class, ConfigTrackingGate::class];
        yield 'PennantTrackingGate' => ['global.driver', TrackingGate::class, PennantTrackingGate::class];
        yield 'a custom TrackingGate' => ['global.driver', TrackingGate::class, CustomTrackingGate::class];
        yield 'a PennantTrackingGate subclass' => ['global.driver', TrackingGate::class, CustomPennantGate::class];
        yield 'ConfigEventSettingsRepository' => ['settings.driver', EventSettingsRepository::class, ConfigEventSettingsRepository::class];
        yield 'DatabaseEventSettingsRepository' => ['settings.driver', EventSettingsRepository::class, DatabaseEventSettingsRepository::class];
        yield 'a custom EventSettingsRepository' => ['settings.driver', EventSettingsRepository::class, CustomSettingsRepository::class];
    }

    /**
     * @param  class-string  $contract
     * @param  class-string  $driver
     */
    #[DataProvider('drivers')]
    public function test_the_configured_driver_class_is_resolved_from_the_container(string $key, string $contract, string $driver): void
    {
        $config = self::stub();
        Arr::set($config, $key, $driver);
        $this->publish($config);

        $this->assertInstanceOf($driver, $this->app->make($contract));
    }

    public function test_the_drivers_come_from_the_container_so_a_host_binding_is_used(): void
    {
        $config = self::stub();
        $config['global']['driver'] = CustomTrackingGate::class;
        $this->publish($config);
        $bound = new CustomTrackingGate;
        $this->app->instance(CustomTrackingGate::class, $bound);

        $this->assertSame($bound, $this->app->make(TrackingGate::class));
    }

    /**
     * @param  class-string  $contract
     */
    #[DataProvider('contracts')]
    public function test_missing_driver_keys_use_the_default_drivers(string $contract): void
    {
        $this->publish(Arr::except(self::stub(), ['global.driver', 'settings.driver']));

        $this->assertInstanceOf(
            $contract === TrackingGate::class ? ConfigTrackingGate::class : ConfigEventSettingsRepository::class,
            $this->app->make($contract),
        );
    }
}
