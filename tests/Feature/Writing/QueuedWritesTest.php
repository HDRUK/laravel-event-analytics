<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Writing;

use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Jobs\WriteTrackedEvent;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\TrackingTestCase;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Hdruk\EventAnalytics\Tracking\PendingEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;

/**
 * The `queue` write mode: the WriteTrackedEvent job is dispatched when the call is made, and a
 * worker writes the row from the scalars captured then. A 4xx or 5xx response after the call
 * doesn't stop it (tested for every mode in WriteModeParityTest).
 */
final class QueuedWritesTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    private const PATH = '/datasets';

    /** A property value that must never reach a report or the failed job's exception. */
    private const SENTINEL_PATH = '/SENTINEL-VALUE-7f3a';

    private const QUEUE = 'analytics';

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
        $this->useDatabaseQueue();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_the_job_writes_the_time_of_the_call_not_the_time_it_runs(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Queue]);
        $this->freezeSecond();
        $calledAt = CarbonImmutable::now('UTC');
        $this->tracker()->track(self::EVENT, ['path' => self::PATH]);

        $this->travel(2)->hours();
        $this->runQueueWorker();

        $this->assertSame($calledAt->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'), $this->row()->created_at);
    }

    public function test_a_subject_deleted_before_the_job_runs_is_still_written(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Queue]);
        $dataset = Dataset::create();
        $this->tracker()->track(self::EVENT, ['path' => self::PATH], $dataset);

        $dataset->delete();
        $this->runQueueWorker();

        $this->assertSame([Dataset::class, $dataset->getKey()], [$this->row()->subject_type, $this->row()->subject_id]);
    }

    public function test_failed_attempts_are_retried_after_5_then_30_seconds_and_not_reported(): void
    {
        // Every backoff is measured on the test's clock, never the real one, which moves on
        // between worker runs (by over a second on a slow run, such as mutation testing's).
        $this->freezeSecond();
        $this->publishWith(['write_mode' => WriteMode::Queue]);
        $this->tracker()->track(self::EVENT, ['path' => self::PATH]);
        Schema::drop('activity_log');

        $this->runQueueWorker();
        $this->assertSame(1, $this->attemptsAfter(4), 'The second attempt ran before its 5 second backoff.');
        $this->assertSame(2, $this->attemptsAfter(1));
        $this->assertSame(2, $this->attemptsAfter(29), 'The third attempt ran before its 30 second backoff.');
        $this->createActivityLogTable();
        $this->travel(1)->seconds();
        $this->runQueueWorker();

        $this->assertCount(1, $this->rows());
        Exceptions::assertNothingReported();
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_the_final_failure_is_reported_once_without_values_and_the_job_fails(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Queue]);
        $this->tracker()->track(self::EVENT, ['path' => self::SENTINEL_PATH]);
        Schema::drop('activity_log');

        $this->runQueueWorker();
        $this->travel(5)->seconds();
        $this->runQueueWorker();
        $this->travel(30)->seconds();
        $this->runQueueWorker();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === 'Tracking "'.self::EVENT.'" ended Failed(write_error), caused by '.QueryException::class.'.'
            && $e->getPrevious() === null);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringStartsWith(TrackingFailedException::class, $failed->exception);
        $this->assertStringNotContainsString(self::SENTINEL_PATH, $failed->exception);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_on_the_sync_connection_a_failed_write_is_reported_at_once_as_it_cant_be_retried(): void
    {
        // Laravel's sync connection runs the job inside the call, and a release there does
        // nothing, so the job would otherwise end without a row or a report.
        config(['queue.default' => 'sync']);
        $this->publishWith(['write_mode' => WriteMode::Queue]);
        Schema::drop('activity_log');

        $result = $this->tracker()->track(self::EVENT, ['path' => self::SENTINEL_PATH]);

        $this->assertSame(TrackStatus::Queued, $result->status);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === 'Tracking "'.self::EVENT.'" ended Failed(write_error), caused by '.QueryException::class.'.'
            && $e->getPrevious() === null);
    }

    public function test_a_dispatch_error_fails_and_is_reported_without_values(): void
    {
        $this->publishWith(['strict' => false, 'write_mode' => WriteMode::Queue]);
        Schema::drop('jobs');

        $result = $this->tracker()->track(self::EVENT, ['path' => self::SENTINEL_PATH]);

        $this->assertSame([TrackStatus::Failed, TrackReason::WriteError], [$result->status, $result->reason]);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === 'Tracking "'.self::EVENT.'" ended Failed(write_error), caused by '.QueryException::class.'.'
            && $e->getPrevious() === null);
    }

    public function test_a_dispatch_error_throws_in_strict_mode(): void
    {
        $this->publishWith(['strict' => true, 'write_mode' => WriteMode::Queue]);
        Schema::drop('jobs');

        $this->expectException(TrackingFailedException::class);
        $this->expectExceptionMessage('Tracking "'.self::EVENT.'" ended Failed(write_error)');

        $this->tracker()->track(self::EVENT, ['path' => self::PATH]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_job_tries_three_times_with_a_5_then_30_second_backoff(): void
    {
        $job = new WriteTrackedEvent(new PendingEvent('pages', 'viewed', 'page_viewed', [], null, null, null, null, CarbonImmutable::now('UTC')));

        $this->assertSame([3, [5, 30]], [$job->tries, $job->backoff]);
    }

    public function test_a_queued_call_returns_queued_and_writes_nothing_until_a_worker_runs(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Queue]);

        $result = $this->tracker()->track(self::EVENT, ['path' => self::PATH]);

        $this->assertSame([TrackStatus::Queued, null, null], [$result->status, $result->reason, $result->activityId]);
        $this->assertSame([], $this->rows());
        $this->runQueueWorker();
        $this->assertCount(1, $this->rows());
    }

    public function test_the_job_goes_on_the_configured_connection_and_queue(): void
    {
        config(['queue.default' => 'sync']);
        $this->publishWith(['write_mode' => WriteMode::Queue, 'queue.connection' => 'database', 'queue.name' => self::QUEUE]);

        $this->tracker()->track(self::EVENT, ['path' => self::PATH]);

        $this->assertSame([], $this->rows(), 'The job ran on the default sync connection.');
        $this->assertSame(self::QUEUE, DB::table('jobs')->sole()->queue);
        $this->runQueueWorker(self::QUEUE);
        $this->assertCount(1, $this->rows());
    }

    /**
     * Moves time on, runs the worker, and gives the number of attempts the job has had.
     */
    private function attemptsAfter(int $seconds): int
    {
        $this->travel($seconds)->seconds();
        $this->runQueueWorker();

        return DB::table('jobs')->sole()->attempts;
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
