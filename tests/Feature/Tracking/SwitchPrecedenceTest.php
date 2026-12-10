<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Gates\PennantTrackingGate;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Hdruk\EventAnalytics\Tracking\TrackResult;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Pennant\Feature;
use Laravel\Pennant\PennantServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The switches, in the order the tracker checks them: the global switch (and activitylog.enabled),
 * then the event's effective `enabled`, then attribution and the event's effective `track_causer`.
 */
final class SwitchPrecedenceTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    private const PROPERTIES = ['path' => '/datasets'];

    /** Fails the event's SafePath rule. */
    private const INVALID_PROPERTIES = ['path' => '//evil.example.com'];

    private const SETTINGS_MIGRATION = __DIR__.'/../../../database/migrations/create_tracked_event_settings_table.php.stub';

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), PennantServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('pennant.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_tracking_enabled_throws_for_an_invalid_config_even_when_activitylog_is_switched_off(): void
    {
        $this->publishWith(['strict' => 'yes']);
        config(['activitylog.enabled' => false]);

        $this->expectException(InvalidConfigException::class);

        $this->tracker()->trackingEnabled();
    }

    public function test_tracking_enabled_lets_a_gate_error_through(): void
    {
        // No Pennant flag is defined, so the gate throws; the caller decides how to handle it.
        $this->publishWith(['global.driver' => PennantTrackingGate::class]);

        $this->expectException(RuntimeException::class);

        $this->tracker()->trackingEnabled();
    }

    public function test_an_invalid_config_throws_even_when_activitylog_is_switched_off(): void
    {
        $this->publishWith(['strict' => false, 'write_mode' => 'sync']);
        config(['activitylog.enabled' => false]);

        $this->expectException(InvalidConfigException::class);

        $this->tracker()->track(self::EVENT, self::PROPERTIES);
    }

    public function test_tracking_switched_off_skips_before_validating_so_invalid_properties_never_throw(): void
    {
        $this->publishWith(['strict' => true, 'global.tracking_enabled' => false]);

        $result = $this->tracker()->track(self::EVENT, self::INVALID_PROPERTIES);

        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledGlobally, $result);
        $this->assertSame([], $this->rows());
        Exceptions::assertNothingReported();
    }

    public function test_tracking_switched_off_skips_an_unknown_event_without_reporting_it(): void
    {
        $this->publishWith(['strict' => true, 'global.tracking_enabled' => false]);

        $result = $this->tracker()->track('nothing.happened');

        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledGlobally, $result);
        Exceptions::assertNothingReported();
    }

    public function test_activitylog_switched_off_is_tracking_switched_off_globally(): void
    {
        $this->publishWith(['strict' => true]);
        config(['activitylog.enabled' => false]);

        $result = $this->tracker()->track(self::EVENT, self::INVALID_PROPERTIES);

        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledGlobally, $result);
        $this->assertSame([], $this->rows());
    }

    public function test_spatie_logging_disabled_at_runtime_is_tracking_switched_off_globally(): void
    {
        // Hosts call this in seeders and imports; Spatie would refuse the write anyway.
        $this->publishWith(['strict' => true]);
        activity()->disableLogging();

        $result = $this->tracker()->track(self::EVENT, self::INVALID_PROPERTIES);

        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledGlobally, $result);
        $this->assertFalse($this->tracker()->trackingEnabled());
        $this->assertSame([], $this->rows());
        Exceptions::assertNothingReported();
    }

    public function test_tracking_resumes_once_spatie_logging_is_enabled_again(): void
    {
        $this->publishWith();
        activity()->disableLogging();
        activity()->enableLogging();

        $this->assertResult(TrackStatus::Written, null, $this->tracker()->track(self::EVENT, self::PROPERTIES));
    }

    public function test_a_disabled_event_skips_before_validating_so_invalid_properties_never_throw(): void
    {
        $this->publishWith(['strict' => true], [self::EVENT => ['enabled' => false]]);

        $result = $this->tracker()->track(self::EVENT, self::INVALID_PROPERTIES);

        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledEvent, $result);
        $this->assertSame([], $this->rows());
        Exceptions::assertNothingReported();
    }

    public function test_an_override_disables_an_event_the_config_enables(): void
    {
        $this->useDatabaseSettings();
        (new DatabaseEventSettingsRepository)->set(self::EVENT, false, null);

        $result = $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledEvent, $result);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unknownFlags(): iterable
    {
        // The tracking flag is read at the first switch, the attribution flag only for the causer.
        yield 'the tracking flag' => ['global.pennant.tracking_flag'];
        yield 'the attribution flag' => ['global.pennant.attribution_flag'];
    }

    #[DataProvider('unknownFlags')]
    public function test_a_gate_error_skips_the_event_and_reports_it_without_writing(string $unknownFlag): void
    {
        $this->publishWith(['strict' => false, 'global.driver' => PennantTrackingGate::class]);
        foreach (['global.pennant.tracking_flag', 'global.pennant.attribution_flag'] as $flagKey) {
            if ($flagKey !== $unknownFlag) {
                Feature::define(config('event-analytics.'.$flagKey), true);
            }
        }

        $result = $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertResult(TrackStatus::Skipped, TrackReason::GateError, $result);
        $this->assertSame([], $this->rows());
        $this->assertReportedFailure(TrackStatus::Skipped, TrackReason::GateError, RuntimeException::class);
    }

    public function test_a_settings_driver_error_skips_the_event_and_reports_it(): void
    {
        $this->publishWith(['strict' => false, 'settings.driver' => DatabaseEventSettingsRepository::class]);

        $result = $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertResult(TrackStatus::Skipped, TrackReason::GateError, $result);
        $this->assertSame([], $this->rows());
        $this->assertReportedFailure(TrackStatus::Skipped, TrackReason::GateError, QueryException::class);
    }

    public function test_a_driver_error_in_strict_mode_throws_a_tracking_failed_exception(): void
    {
        $this->publishWith(['strict' => true, 'settings.driver' => DatabaseEventSettingsRepository::class]);

        try {
            $this->tracker()->track(self::EVENT, self::PROPERTIES);
            $this->fail('A driver error in strict mode should throw.');
        } catch (TrackingFailedException $e) {
            $this->assertSame('Tracking "'.self::EVENT.'" ended Skipped(gate_error), caused by '.QueryException::class.'.', $e->getMessage());
        }

        $this->assertSame([], $this->rows());
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: bool, 1: bool, 2: bool}>
     */
    public static function globalSwitches(): iterable
    {
        yield 'both on' => [true, true, true];
        yield 'the tracking switch off' => [false, true, false];
        yield 'activitylog.enabled false' => [true, false, false];
        yield 'both off' => [false, false, false];
    }

    #[DataProvider('globalSwitches')]
    public function test_tracking_enabled_reads_both_global_switches(bool $switch, bool $activitylog, bool $expected): void
    {
        $this->publishWith(['global.tracking_enabled' => $switch]);
        config(['activitylog.enabled' => $activitylog]);

        $this->assertSame($expected, $this->tracker()->trackingEnabled());
    }

    /**
     * The toggle truth table: global tracking, global attribution, the event's `enabled` and
     * `track_causer`, then whether a row is written and whether it has the signed-in causer.
     *
     * @return iterable<string, array{0: bool, 1: bool, 2: bool, 3: bool, 4: ?TrackReason, 5: bool}>
     */
    public static function truthTable(): iterable
    {
        foreach ([true, false] as $attribution) {
            foreach ([true, false] as $enabled) {
                foreach ([true, false] as $trackCauser) {
                    yield 'tracking off, attribution '.self::onOff($attribution).', event '.self::onOff($enabled).', causer '.self::onOff($trackCauser) => [false, $attribution, $enabled, $trackCauser, TrackReason::DisabledGlobally, false];
                }
            }
        }
        foreach ([true, false] as $attribution) {
            foreach ([true, false] as $trackCauser) {
                yield 'tracking on, attribution '.self::onOff($attribution).', event off, causer '.self::onOff($trackCauser) => [true, $attribution, false, $trackCauser, TrackReason::DisabledEvent, false];
            }
        }
        foreach ([true, false] as $trackCauser) {
            yield 'tracking on, attribution off, event on, causer '.self::onOff($trackCauser) => [true, false, true, $trackCauser, null, false];
        }
        yield 'tracking on, attribution on, event on, causer off' => [true, true, true, false, null, false];
        yield 'tracking on, attribution on, event on, causer on' => [true, true, true, true, null, true];
    }

    #[DataProvider('truthTable')]
    public function test_each_row_of_the_truth_table_with_the_config_gate(bool $tracking, bool $attribution, bool $enabled, bool $trackCauser, ?TrackReason $skipped, bool $causer): void
    {
        $this->publishWith(
            ['global.tracking_enabled' => $tracking, 'global.attribution_enabled' => $attribution],
            [self::EVENT => ['enabled' => $enabled, 'track_causer' => $trackCauser]],
        );

        $this->assertTruthTableRow($skipped, $causer);
    }

    #[DataProvider('truthTable')]
    public function test_each_row_of_the_truth_table_with_the_pennant_gate(bool $tracking, bool $attribution, bool $enabled, bool $trackCauser, ?TrackReason $skipped, bool $causer): void
    {
        $this->publishWith(
            ['global.driver' => PennantTrackingGate::class],
            [self::EVENT => ['enabled' => $enabled, 'track_causer' => $trackCauser]],
        );
        Feature::define(config('event-analytics.global.pennant.tracking_flag'), $tracking);
        Feature::define(config('event-analytics.global.pennant.attribution_flag'), $attribution);

        $this->assertTruthTableRow($skipped, $causer);
    }

    public function test_an_override_enables_an_event_the_config_disables(): void
    {
        $this->useDatabaseSettings([self::EVENT => ['enabled' => false]]);
        (new DatabaseEventSettingsRepository)->set(self::EVENT, true, null);

        $this->assertSame(TrackStatus::Written, $this->tracker()->track(self::EVENT, self::PROPERTIES)->status);
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool}>
     */
    public static function causerOverrides(): iterable
    {
        yield 'the override turns the causer off' => [true, false];
        yield 'the override turns the causer on' => [false, true];
    }

    #[DataProvider('causerOverrides')]
    public function test_an_override_of_track_causer_wins_over_the_config(bool $configured, bool $override): void
    {
        $this->useDatabaseSettings([self::EVENT => ['track_causer' => $configured]]);
        (new DatabaseEventSettingsRepository)->set(self::EVENT, null, $override);
        $user = User::create();
        $this->actingAs($user);

        $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertSame($override ? $user->getKey() : null, $this->row()->causer_id);
    }

    private function assertTruthTableRow(?TrackReason $skipped, bool $causer): void
    {
        $user = User::create();
        $this->actingAs($user);

        $result = $this->tracker()->track(self::EVENT, self::PROPERTIES);

        if ($skipped !== null) {
            $this->assertResult(TrackStatus::Skipped, $skipped, $result);
            $this->assertSame([], $this->rows());

            return;
        }

        $this->assertSame(TrackStatus::Written, $result->status);
        $row = $this->row();
        $this->assertSame($causer ? [$user->getMorphClass(), $user->getKey()] : [null, null], [$row->causer_type, $row->causer_id]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $eventChanges
     */
    private function useDatabaseSettings(array $eventChanges = []): void
    {
        (require self::SETTINGS_MIGRATION)->up();
        $this->publishWith(['settings.driver' => DatabaseEventSettingsRepository::class], $eventChanges);
    }

    private function assertResult(TrackStatus $status, ?TrackReason $reason, TrackResult $result): void
    {
        $this->assertSame([$status, $reason], [$result->status, $result->reason]);
    }

    /**
     * @param  class-string  $cause
     */
    private function assertReportedFailure(TrackStatus $status, TrackReason $reason, string $cause): void
    {
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->key === self::EVENT
            && $e->status === $status
            && $e->reason === $reason
            && $e->causeClass === $cause
            && $e->getPrevious() === null);
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }

    private static function onOff(bool $value): string
    {
        return $value ? 'on' : 'off';
    }
}
