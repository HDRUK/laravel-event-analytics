<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Settings;

use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Hdruk\EventAnalytics\Settings\EventSettings;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\FixtureSchema;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

final class DatabaseEventSettingsRepositoryTest extends TestCase
{
    private const MIGRATION = __DIR__.'/../../../database/migrations/create_tracked_event_settings_table.php.stub';

    private const TABLE = 'tracked_event_settings';

    /** The activitylog connection: a database of its own, apart from the default connection. */
    private const CONNECTION = 'activity';

    /** A cache store of its own, so a test can clear the settings cache alone. */
    private const CACHE_STORE = 'settings';

    private const EVENT = 'pages.viewed';

    private const OTHER_EVENT = 'pages.printed';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('database.connections.'.self::CONNECTION, ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('activitylog.database_connection', self::CONNECTION);
        $app['config']->set('cache.stores.'.self::CACHE_STORE, ['driver' => 'array']);

        $config = self::stub();
        $config['settings']['cache_store'] = self::CACHE_STORE;
        $this->publish($config, $app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        (require self::MIGRATION)->up();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: callable(DatabaseEventSettingsRepository): mixed}>
     */
    public static function operations(): iterable
    {
        yield 'get' => [fn (DatabaseEventSettingsRepository $repository) => $repository->get(self::EVENT)];
        yield 'set' => [fn (DatabaseEventSettingsRepository $repository) => $repository->set(self::EVENT, true, null)];
        yield 'reset' => [fn (DatabaseEventSettingsRepository $repository) => $repository->reset(self::EVENT)];
    }

    /**
     * @param  callable(DatabaseEventSettingsRepository): mixed  $operation
     */
    #[DataProvider('operations')]
    public function test_a_database_error_is_a_driver_error(callable $operation): void
    {
        Schema::connection(self::CONNECTION)->drop(self::TABLE);

        // Thrown, never turned into "no overrides": the tracker makes it Skipped(gate_error).
        $this->expectException(QueryException::class);

        $operation(new DatabaseEventSettingsRepository);
    }

    public function test_a_failed_read_is_not_cached(): void
    {
        $repository = new DatabaseEventSettingsRepository;
        Schema::connection(self::CONNECTION)->rename(self::TABLE, 'moved');

        try {
            $repository->get(self::EVENT);
            $this->fail('The read should have failed.');
        } catch (QueryException) {
        }

        Schema::connection(self::CONNECTION)->rename('moved', self::TABLE);
        $this->table()->insert(['event_key' => self::EVENT, 'enabled' => false, 'track_causer' => null]);

        $this->assertOverrides(false, null, $repository->get(self::EVENT));
    }

    public function test_set_clears_the_cached_read(): void
    {
        $repository = new DatabaseEventSettingsRepository;
        $this->assertOverrides(null, null, $repository->get(self::EVENT));

        $repository->set(self::EVENT, false, true);

        $this->assertOverrides(false, true, $repository->get(self::EVENT));
    }

    public function test_reset_clears_the_cached_read(): void
    {
        $repository = new DatabaseEventSettingsRepository;
        $repository->set(self::EVENT, false, false);
        $this->assertOverrides(false, false, $repository->get(self::EVENT));

        $repository->reset(self::EVENT);

        $this->assertOverrides(null, null, $repository->get(self::EVENT));
    }

    public function test_changing_one_event_leaves_the_others_cached_reads_correct(): void
    {
        $repository = new DatabaseEventSettingsRepository;
        $repository->set(self::OTHER_EVENT, true, true);
        $this->assertOverrides(true, true, $repository->get(self::OTHER_EVENT));

        $repository->set(self::EVENT, false, false);
        $repository->reset(self::EVENT);

        $this->assertOverrides(true, true, $repository->get(self::OTHER_EVENT));
    }

    public function test_a_cache_ttl_of_zero_turns_the_cache_off(): void
    {
        $config = self::stub();
        $config['settings']['cache_store'] = self::CACHE_STORE;
        $config['settings']['cache_ttl'] = 0;
        $this->publish($config);
        $repository = new DatabaseEventSettingsRepository;
        $repository->get(self::EVENT);

        $this->table()->insert(['event_key' => self::EVENT, 'enabled' => false, 'track_causer' => false]);

        $this->assertOverrides(false, false, $repository->get(self::EVENT));
    }

    public function test_the_table_is_only_on_the_activitylog_connection(): void
    {
        (new DatabaseEventSettingsRepository)->set(self::EVENT, true, null);

        $this->assertSame(1, $this->table()->count());
        $this->assertFalse(Schema::hasTable(self::TABLE));
    }

    public function test_the_event_key_is_unique(): void
    {
        $this->table()->insert(['event_key' => self::EVENT]);

        $this->expectException(QueryException::class);

        $this->table()->insert(['event_key' => self::EVENT]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_migration_creates_the_settings_table_on_the_activitylog_connection(): void
    {
        $this->assertSame(
            ['id', 'event_key', 'enabled', 'track_causer', 'created_at', 'updated_at'],
            Schema::connection(self::CONNECTION)->getColumnListing(self::TABLE),
        );

        (require self::MIGRATION)->down();

        $this->assertFalse(Schema::connection(self::CONNECTION)->hasTable(self::TABLE));
    }

    public function test_an_event_with_no_row_has_no_overrides(): void
    {
        $this->assertOverrides(null, null, (new DatabaseEventSettingsRepository)->get(self::EVENT));
    }

    /**
     * @return iterable<string, array{0: ?bool, 1: ?bool}>
     */
    public static function overrides(): iterable
    {
        foreach ([true, false, null] as $enabled) {
            foreach ([true, false, null] as $trackCauser) {
                yield json_encode([$enabled, $trackCauser]) => [$enabled, $trackCauser];
            }
        }
    }

    #[DataProvider('overrides')]
    public function test_set_stores_the_overrides_that_get_returns(?bool $enabled, ?bool $trackCauser): void
    {
        $repository = new DatabaseEventSettingsRepository;

        $repository->set(self::EVENT, $enabled, $trackCauser);

        $this->assertOverrides($enabled, $trackCauser, $repository->get(self::EVENT));
    }

    public function test_set_again_updates_the_one_row_and_keeps_when_it_was_created(): void
    {
        $repository = new DatabaseEventSettingsRepository;
        $this->travelTo('2026-01-01 09:00:00');
        $repository->set(self::EVENT, false, null);
        $this->travelTo('2026-01-02 09:00:00');

        $repository->set(self::EVENT, true, false);

        $row = $this->table()->sole();
        $this->assertSame(['2026-01-01 09:00:00', '2026-01-02 09:00:00'], [$row->created_at, $row->updated_at]);
        $this->assertOverrides(true, false, $repository->get(self::EVENT));
    }

    public function test_reset_removes_only_that_events_overrides(): void
    {
        $repository = new DatabaseEventSettingsRepository;
        $repository->set(self::EVENT, false, false);
        $repository->set(self::OTHER_EVENT, false, false);

        $repository->reset(self::EVENT);

        $this->assertSame([self::OTHER_EVENT], $this->table()->pluck('event_key')->all());
        $this->assertOverrides(false, false, $repository->get(self::OTHER_EVENT));
    }

    public function test_reads_are_cached_in_the_configured_store(): void
    {
        $repository = new DatabaseEventSettingsRepository;
        $repository->get(self::EVENT);
        $this->table()->insert(['event_key' => self::EVENT, 'enabled' => false, 'track_causer' => false]);

        $this->assertOverrides(null, null, $repository->get(self::EVENT));

        Cache::store(self::CACHE_STORE)->flush();

        $this->assertOverrides(false, false, $repository->get(self::EVENT));
    }

    public function test_a_cached_read_expires_after_the_cache_ttl(): void
    {
        $config = self::stub();
        $config['settings']['cache_store'] = self::CACHE_STORE;
        $config['settings']['cache_ttl'] = 60;
        $this->publish($config);
        $repository = new DatabaseEventSettingsRepository;
        $repository->get(self::EVENT);
        $this->table()->insert(['event_key' => self::EVENT, 'enabled' => false, 'track_causer' => false]);

        $this->travel(59)->seconds();
        $this->assertOverrides(null, null, $repository->get(self::EVENT));

        $this->travel(1)->seconds();
        $this->assertOverrides(false, false, $repository->get(self::EVENT));
    }

    public function test_a_null_cache_store_uses_the_default_store(): void
    {
        $config = self::stub();
        $config['settings']['cache_store'] = null;
        $this->publish($config);
        $repository = new DatabaseEventSettingsRepository;
        $repository->get(self::EVENT);
        $this->table()->insert(['event_key' => self::EVENT, 'enabled' => false, 'track_causer' => false]);

        Cache::store(self::CACHE_STORE)->flush();
        $this->assertOverrides(null, null, $repository->get(self::EVENT));

        Cache::flush();
        $this->assertOverrides(false, false, $repository->get(self::EVENT));
    }

    #[DataProvider('overrides')]
    public function test_the_effective_values_are_the_overrides_else_the_registrys(?bool $enabled, ?bool $trackCauser): void
    {
        $repository = new DatabaseEventSettingsRepository;
        $repository->set(self::EVENT, $enabled, $trackCauser);
        $definition = new EventDefinition(self::EVENT, FixtureSchema::class, enabled: true, trackCauser: false);

        $settings = $repository->get(self::EVENT);

        $this->assertSame($enabled ?? true, $settings->enabledFor($definition));
        $this->assertSame($trackCauser ?? false, $settings->trackCauserFor($definition));
    }

    private function table(): Builder
    {
        return DB::connection(self::CONNECTION)->table(self::TABLE);
    }

    /**
     * Strict, unlike assertEquals() on the objects, which would treat false and null as equal.
     */
    private function assertOverrides(?bool $enabled, ?bool $trackCauser, EventSettings $settings): void
    {
        $this->assertSame(['enabled' => $enabled, 'trackCauser' => $trackCauser], ['enabled' => $settings->enabled, 'trackCauser' => $settings->trackCauser]);
    }
}
