<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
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

        // Spatie's stubs declare named classes, so each is loaded once per process and run by name.
        foreach (self::SPATIE_MIGRATION_CLASSES as $migration => $class) {
            require_once self::SPATIE_MIGRATIONS.$migration.'.php.stub';
            (new $class)->up();
        }

        foreach (['users', 'datasets', 'enquiries'] as $table) {
            Schema::create($table, function (Blueprint $table): void {
                $table->id();
                $table->timestamps();
            });
        }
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
