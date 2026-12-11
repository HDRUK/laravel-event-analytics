<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Choosing the write mode: the event's own `write_mode` if set, otherwise the global one.
 */
final class WriteModeTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: WriteMode}>
     */
    public static function unbuiltModes(): iterable
    {
        yield 'defer' => [WriteMode::Defer];
        yield 'queue' => [WriteMode::Queue];
    }

    #[DataProvider('unbuiltModes')]
    public function test_a_mode_not_built_yet_throws_rather_than_writing_in_the_wrong_mode(WriteMode $mode): void
    {
        $this->publishWith(['write_mode' => $mode]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("The {$mode->value} write mode is not available yet.");

        $this->tracker()->track(self::EVENT, ['path' => '/']);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_sync_writes_the_row_during_the_call(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Sync]);

        $result = $this->tracker()->track(self::EVENT, ['path' => '/']);

        $this->assertSame(TrackStatus::Written, $result->status);
        $this->assertCount(1, $this->rows());
    }

    public function test_an_events_own_write_mode_replaces_the_global_one(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Queue], [self::EVENT => ['write_mode' => WriteMode::Sync]]);

        $this->assertSame(TrackStatus::Written, $this->tracker()->track(self::EVENT, ['path' => '/'])->status);
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
