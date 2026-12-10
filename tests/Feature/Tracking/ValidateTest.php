<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\UnknownEventException;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;

/**
 * EventTracker::validate(): checks an event and its properties without checking any switch or
 * writing anything. It throws for bad input in every mode.
 */
final class ValidateTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_an_unknown_event_throws_even_in_non_strict_mode(): void
    {
        $this->publishWith(['strict' => false]);

        $this->expectException(UnknownEventException::class);

        $this->tracker()->validate('nothing.happened');
    }

    public function test_invalid_properties_throw_keyed_by_property_even_in_non_strict_mode(): void
    {
        $this->publishWith(['strict' => false]);

        try {
            $this->tracker()->validate(self::EVENT, ['path' => '//evil.example.com']);
            $this->fail('Invalid properties should throw.');
        } catch (ValidationException $e) {
            $this->assertSame(['properties.path'], array_keys($e->errors()));
        }

        Exceptions::assertNothingReported();
    }

    public function test_an_invalid_config_throws(): void
    {
        $this->publishWith(['write_mode' => 'sync']);

        $this->expectException(InvalidConfigException::class);

        $this->tracker()->validate(self::EVENT, ['path' => '/']);
    }

    public function test_no_switch_is_checked_and_nothing_is_written(): void
    {
        $this->publishWith(['global.tracking_enabled' => false], [self::EVENT => ['enabled' => false]]);

        $pending = $this->tracker()->validate(self::EVENT, ['path' => '/datasets']);

        $this->assertSame(['path' => '/datasets'], $pending->properties);
        $this->assertSame([], $this->rows());
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_it_returns_the_event_as_it_would_be_written_without_a_causer(): void
    {
        $this->publishWith();
        $dataset = Dataset::create();

        $pending = $this->tracker()->validate(self::EVENT, ['path' => '/datasets', 'unvalidated' => 'dropped'], $dataset);

        $this->assertSame(
            ['pages', 'viewed', 'page_viewed', ['path' => '/datasets'], $dataset->getMorphClass(), $dataset->getKey(), null, null],
            [$pending->logName, $pending->event, $pending->description, $pending->properties, $pending->subjectType, $pending->subjectId, $pending->causerType, $pending->causerId],
        );
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
