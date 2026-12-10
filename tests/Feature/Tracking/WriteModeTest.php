<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Choosing the write mode: the event's own `write_mode` if set, otherwise the global one.
 */
final class WriteModeTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: WriteMode, 1: TrackStatus}>
     */
    public static function modes(): iterable
    {
        yield 'sync' => [WriteMode::Sync, TrackStatus::Written];
        yield 'defer' => [WriteMode::Defer, TrackStatus::Deferred];
        yield 'queue' => [WriteMode::Queue, TrackStatus::Queued];
    }

    #[DataProvider('modes')]
    public function test_the_global_mode_gives_its_status(WriteMode $mode, TrackStatus $status): void
    {
        $this->publishWith(['write_mode' => $mode]);

        $this->assertSame($status, $this->tracker()->track(self::EVENT, ['path' => '/'])->status);
    }

    #[DataProvider('modes')]
    public function test_an_events_own_mode_replaces_the_global_one(WriteMode $mode, TrackStatus $status): void
    {
        $other = $mode === WriteMode::Sync ? WriteMode::Defer : WriteMode::Sync;
        $this->publishWith(['write_mode' => $other], [self::EVENT => ['write_mode' => $mode]]);

        $this->assertSame($status, $this->tracker()->track(self::EVENT, ['path' => '/'])->status);
    }

    public function test_sync_writes_the_row_during_the_call(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Sync]);

        $result = $this->tracker()->track(self::EVENT, ['path' => '/']);

        $this->assertSame(TrackStatus::Written, $result->status);
        $this->assertCount(1, $this->rows());
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
