<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A row that can't be written. ActivityWriter is final, so the failure is caused by dropping the
 * activity_log table rather than by mocking the writer.
 */
final class WriteErrorTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    /** A property value that must never reach a report: a failed insert's SQL bindings hold it. */
    private const SENTINEL_PATH = '/SENTINEL-VALUE-7f3a';

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_a_sync_write_error_fails_and_reports_no_values_or_bindings(): void
    {
        $this->publishWith(['strict' => false]);
        Schema::drop('activity_log');

        $result = $this->tracker()->track(self::EVENT, ['path' => self::SENTINEL_PATH]);

        $this->assertSame([TrackStatus::Failed, TrackReason::WriteError, null], [$result->status, $result->reason, $result->activityId]);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === 'Tracking "'.self::EVENT.'" ended Failed(write_error), caused by '.QueryException::class.'.'
            && $e->getPrevious() === null);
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
    public function test_a_write_error_in_strict_mode_chains_the_cause_only_in_local_and_testing(string $environment, bool $chained): void
    {
        // Chained only where its SQL helps debugging; elsewhere its bindings must never be logged.
        $this->publishWith(['strict' => true]);
        $this->app['env'] = $environment;
        Schema::drop('activity_log');

        try {
            $this->tracker()->track(self::EVENT, ['path' => self::SENTINEL_PATH]);
            $this->fail('A write error in strict mode should throw.');
        } catch (TrackingFailedException $e) {
            $this->assertSame($chained ? QueryException::class : null, $e->getPrevious() ? $e->getPrevious()::class : null);
            $this->assertSame(QueryException::class, $e->causeClass);
            $this->assertStringNotContainsString('SENTINEL', $e->getMessage());
        }
    }

    public function test_a_sync_row_rolls_back_with_the_callers_transaction(): void
    {
        $this->publishWith();

        DB::beginTransaction();
        $result = $this->tracker()->track(self::EVENT, ['path' => '/datasets']);
        DB::rollBack();

        $this->assertSame(TrackStatus::Written, $result->status);
        $this->assertSame([], $this->rows());
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
