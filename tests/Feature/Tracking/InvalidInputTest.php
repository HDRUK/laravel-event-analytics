<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Exceptions\UnknownEventException;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Bad input from server code: in non-strict mode it is reported and the call returns Failed, so
 * the host request carries on; in strict mode it throws.
 */
final class InvalidInputTest extends TrackingTestCase
{
    private const UNKNOWN_EVENT = 'nothing.happened';

    private const REFERRAL = 'clicks.clicked_referral_link';

    /** A value that must never appear in a result, a message or a report. */
    private const SENTINEL = 'javascript:SENTINEL-VALUE-7f3a';

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_an_unknown_event_fails_and_is_reported_without_throwing(): void
    {
        $this->publishWith(['strict' => false]);

        $result = $this->tracker()->track(self::UNKNOWN_EVENT);

        $this->assertSame([TrackStatus::Failed, TrackReason::UnknownEvent, null], [$result->status, $result->reason, $result->errors]);
        $this->assertSame([], $this->rows());
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->key === self::UNKNOWN_EVENT
            && $e->reason === TrackReason::UnknownEvent
            && $e->causeClass === UnknownEventException::class);
    }

    public function test_an_unknown_event_throws_in_strict_mode(): void
    {
        $this->publishWith(['strict' => true]);

        $this->expectException(UnknownEventException::class);

        $this->tracker()->track(self::UNKNOWN_EVENT);
    }

    public function test_invalid_properties_fail_with_each_property_and_message_but_never_a_value(): void
    {
        $this->publishWith(['strict' => false]);

        $result = $this->tracker()->track(self::REFERRAL, [
            'destination' => self::SENTINEL,
            'destination_url' => self::SENTINEL,
            'source_path' => '/about',
        ]);

        $this->assertSame([TrackStatus::Failed, TrackReason::InvalidProperties], [$result->status, $result->reason]);
        $this->assertSame(['properties.destination', 'properties.destination_url'], array_keys($result->errors ?? []));
        $this->assertStringNotContainsString('SENTINEL', (string) json_encode($result->errors));
        $this->assertSame([], $this->rows());
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->reason === TrackReason::InvalidProperties
            && $e->causeClass === ValidationException::class
            && ! str_contains($e->getMessage(), 'SENTINEL'));
    }

    public function test_invalid_properties_throw_a_validation_exception_keyed_by_property_in_strict_mode(): void
    {
        $this->publishWith(['strict' => true]);

        try {
            $this->tracker()->track(self::REFERRAL, ['destination' => self::SENTINEL]);
            $this->fail('Invalid properties should throw in strict mode.');
        } catch (ValidationException $e) {
            $this->assertSame(['properties.destination', 'properties.destination_url', 'properties.source_path'], array_keys($e->errors()));
            $this->assertStringNotContainsString('SENTINEL', (string) json_encode($e->errors()));
        }

        $this->assertSame([], $this->rows());
    }

    public function test_properties_over_the_global_size_limit_fail_on_properties(): void
    {
        $this->publishWith(['strict' => false, 'max_properties_bytes' => 20]);

        $result = $this->tracker()->track('pages.viewed', ['path' => '/a-path-longer-than-the-limit']);

        $this->assertSame([TrackStatus::Failed, TrackReason::InvalidProperties], [$result->status, $result->reason]);
        $this->assertSame(['properties'], array_keys($result->errors ?? []));
        $this->assertSame([], $this->rows());
    }

    public function test_properties_over_the_size_limit_throw_in_strict_mode(): void
    {
        $this->publishWith(['strict' => true, 'max_properties_bytes' => 20]);

        $this->expectException(ValidationException::class);

        $this->tracker()->track('pages.viewed', ['path' => '/a-path-longer-than-the-limit']);
    }

    public function test_an_events_own_size_limit_replaces_the_global_one(): void
    {
        $this->publishWith(['strict' => false, 'max_properties_bytes' => 20], ['pages.viewed' => ['max_properties_bytes' => 200]]);

        $result = $this->tracker()->track('pages.viewed', ['path' => '/a-path-longer-than-the-limit']);

        $this->assertSame(TrackStatus::Written, $result->status);
    }

    /**
     * Each environment, and whether it is one where errors may carry debugging detail.
     *
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function environments(): iterable
    {
        yield 'local' => ['local', true];
        yield 'testing' => ['testing', true];
        yield 'staging' => ['staging', false];
        yield 'production' => ['production', false];
    }

    #[DataProvider('environments')]
    public function test_strict_mode_defaults_to_on_in_local_and_testing_and_off_elsewhere(string $environment, bool $strict): void
    {
        $this->publishWith(['strict' => null]);
        $this->app['env'] = $environment;

        try {
            $result = $this->tracker()->track(self::UNKNOWN_EVENT);
            $this->assertFalse($strict, "Strict mode should throw in $environment.");
            $this->assertSame(TrackStatus::Failed, $result->status);
        } catch (UnknownEventException) {
            $this->assertTrue($strict, "Strict mode should be off in $environment.");
        }
    }

    public function test_strict_mode_set_to_false_never_throws_for_bad_input_even_in_testing(): void
    {
        $this->publishWith(['strict' => false]);

        $this->assertSame(TrackStatus::Failed, $this->tracker()->track(self::UNKNOWN_EVENT)->status);
        $this->assertSame(TrackStatus::Failed, $this->tracker()->track(self::REFERRAL)->status);
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
