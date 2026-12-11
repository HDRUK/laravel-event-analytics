<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ActivitylogServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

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
     * Publishes the stub with some keys changed. Event fields are changed separately, because an
     * event key's dot can't be part of a dot-notation path.
     *
     * @param  array<string, mixed>  $changes  dot-notation key => value
     * @param  array<string, array<string, mixed>>  $eventChanges  event key => field => value
     */
    protected function publishWith(array $changes = [], array $eventChanges = []): void
    {
        $config = self::stub();
        foreach ($changes as $key => $value) {
            Arr::set($config, $key, $value);
        }
        foreach ($eventChanges as $event => $fields) {
            $config['events'][$event] = [...$config['events'][$event] ?? [], ...$fields];
        }

        $this->publish($config);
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
