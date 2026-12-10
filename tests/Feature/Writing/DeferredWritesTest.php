<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Writing;

use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\TrackingTestCase;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The `defer` write mode: the row is written after the response is sent, through Laravel's
 * defer() with always(), so a 4xx or 5xx response doesn't stop it (tested for every mode in
 * WriteModeParityTest).
 */
final class DeferredWritesTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    private const PATH = '/datasets';

    /** A property value that must never reach a report. */
    private const SENTINEL_PATH = '/SENTINEL-VALUE-7f3a';

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_a_deferred_write_error_is_reported_without_values(): void
    {
        $this->publishWith(['strict' => false, 'write_mode' => WriteMode::Defer]);
        $result = $this->tracker()->track(self::EVENT, ['path' => self::SENTINEL_PATH]);
        Schema::drop('activity_log');

        $this->runDeferredCallbacks();

        $this->assertSame(TrackStatus::Deferred, $result->status);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === 'Tracking "'.self::EVENT.'" ended Failed(write_error), caused by '.QueryException::class.'.'
            && $e->getPrevious() === null);
    }

    public function test_a_deferred_write_error_is_reported_not_thrown_in_strict_mode(): void
    {
        // The response has been sent by then, so there is no caller to throw to.
        $this->publishWith(['strict' => true, 'write_mode' => WriteMode::Defer]);
        $this->tracker()->track(self::EVENT, ['path' => self::SENTINEL_PATH]);
        Schema::drop('activity_log');

        $this->runDeferredCallbacks();

        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->reason === TrackReason::WriteError && $e->getPrevious() === null);
    }

    public function test_spatie_logging_disabled_before_a_deferred_write_is_reported_as_a_write_error(): void
    {
        // Tracking was on when the call ran, so the row was expected: losing it is reported.
        $this->publishWith(['strict' => false, 'write_mode' => WriteMode::Defer]);
        $this->tracker()->track(self::EVENT, ['path' => self::PATH]);
        activity()->disableLogging();

        $this->runDeferredCallbacks();

        $this->assertSame([], $this->rows());
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === 'Tracking "'.self::EVENT.'" ended Failed(write_error), caused by '.RuntimeException::class.'.');
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_row_is_written_after_the_response_not_during_the_request(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Defer]);

        Route::get('/tracks', function (): array {
            $result = $this->tracker()->track(self::EVENT, ['path' => self::PATH]);

            // What the route sees during the request: the result, and the rows written so far.
            return ['status' => $result->status->name, 'rows' => DB::table('activity_log')->count()];
        });

        $this->get('/tracks')->assertExactJson(['status' => 'Deferred', 'rows' => 0]);

        $this->assertSame(self::PATH, json_decode($this->row()->properties, true)['path']);
    }

    public function test_a_deferred_call_returns_deferred_with_no_activity_id(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Defer]);

        $result = $this->tracker()->track(self::EVENT, ['path' => self::PATH]);

        $this->assertSame([TrackStatus::Deferred, null, null], [$result->status, $result->reason, $result->activityId]);
        $this->assertSame([], $this->rows());
        $this->runDeferredCallbacks();
        $this->assertCount(1, $this->rows());
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
