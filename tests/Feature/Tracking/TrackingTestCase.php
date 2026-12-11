<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Tests\TestCase;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Hdruk\EventAnalytics\Tracking\TrackResult;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\ActivitylogServiceProvider;
use stdClass;

/**
 * For tests that write rows: Spatie's activity_log table, as its own migrations create it, and
 * tables for the fixture models (users, datasets, enquiries), in the in-memory test database.
 */
abstract class TrackingTestCase extends TestCase
{
    private const SPATIE_MIGRATIONS = __DIR__.'/../../../vendor/spatie/laravel-activitylog/database/migrations/';

    /** Testbench's copy of Laravel's jobs, job_batches and failed_jobs migration. */
    private const JOBS_MIGRATION = __DIR__.'/../../../vendor/orchestra/testbench-core/laravel/migrations/0001_01_01_000002_testbench_create_jobs_table.php';

    /** Spatie's migration stubs, in the order they run, with the class each declares. */
    private const SPATIE_MIGRATION_CLASSES = [
        'create_activity_log_table' => 'CreateActivityLogTable',
        'add_event_column_to_activity_log_table' => 'AddEventColumnToActivityLogTable',
        'add_batch_uuid_column_to_activity_log_table' => 'AddBatchUuidColumnToActivityLogTable',
    ];

    /**
     * Each environment, and whether strict mode is on there by default: where errors may carry
     * debugging detail.
     *
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function environmentsAndDefaultStrictness(): iterable
    {
        yield 'local' => ['local', true];
        yield 'testing' => ['testing', true];
        yield 'staging' => ['staging', false];
        yield 'production' => ['production', false];
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ActivitylogServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Reported tracking failures are asserted on, never logged.
        Exceptions::fake();
        $this->createActivityLogTable();

        foreach (['users', 'datasets', 'enquiries'] as $table) {
            Schema::create($table, function (Blueprint $table): void {
                $table->id();
                $table->timestamps();
            });
        }
    }

    /**
     * Creates activity_log as Spatie's migrations do; also used to bring it back after a test drops
     * it to cause a write error.
     */
    protected function createActivityLogTable(): void
    {
        // Spatie's stubs declare named classes, so each is loaded once per process and run by name.
        foreach (self::SPATIE_MIGRATION_CLASSES as $migration => $class) {
            require_once self::SPATIE_MIGRATIONS.$migration.'.php.stub';
            (new $class)->up();
        }
    }

    /**
     * Makes the in-memory database the default queue, with its jobs and failed_jobs tables, so a
     * test can run a real worker.
     */
    protected function useDatabaseQueue(): void
    {
        (require self::JOBS_MIGRATION)->up();

        config(['queue.default' => 'database', 'queue.failed.database' => 'testing']);
    }

    /**
     * Runs what Laravel runs once the response is sent, or a command or job finishes.
     */
    protected function runDeferredCallbacks(): void
    {
        $this->app->make(DeferredCallbackCollection::class)->invoke();
    }

    /**
     * Runs a queue worker on the database queue until no job is ready, as `queue:work` does.
     */
    protected function runQueueWorker(string $queue = 'default'): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--stop-when-empty' => true, '--sleep' => 0]);
    }

    /**
     * Asserts one TrackingFailedException was reported, with this message, and nothing written.
     */
    protected function assertReportedOnce(string $message): void
    {
        $this->assertSame([], $this->rows());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->getMessage() === $message && $e->getPrevious() === null);
    }

    protected function assertResult(TrackStatus $status, ?TrackReason $reason, TrackResult $result): void
    {
        $this->assertSame([$status, $reason], [$result->status, $result->reason]);
    }

    protected function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }

    /**
     * The activity_log rows, oldest first, as stored.
     *
     * @return list<stdClass>
     */
    protected function rows(): array
    {
        return DB::table('activity_log')->orderBy('id')->get()->all();
    }

    /**
     * The one activity_log row; fails if there isn't exactly one.
     */
    protected function row(): stdClass
    {
        $rows = $this->rows();
        $this->assertCount(1, $rows);

        return $rows[0];
    }
}
