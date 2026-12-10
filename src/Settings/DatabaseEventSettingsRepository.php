<?php

namespace Hdruk\EventAnalytics\Settings;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache as CacheManager;
use Illuminate\Support\Facades\DB;

/**
 * Stores per-event overrides in the tracked_event_settings table, on the activitylog connection
 * (activitylog.database_connection). Publish its migration with
 * `vendor:publish --tag=event-analytics-migrations`.
 *
 * Reads are cached in `settings.cache_store` for `settings.cache_ttl` seconds; a TTL of 0 turns
 * the cache off. set() and reset() clear the event's cached read. A database or cache error is
 * thrown, never turned into "no overrides": the tracker treats it as a driver error.
 */
final class DatabaseEventSettingsRepository implements EventSettingsRepository
{
    private const TABLE = 'tracked_event_settings';

    private const CACHE_PREFIX = 'event-analytics:settings:';

    public function get(string $key): EventSettings
    {
        // Cached as an array, not an EventSettings object: some cache stores refuse to
        // unserialise objects of classes they don't allow.
        $overrides = $this->cache()->remember(self::CACHE_PREFIX.$key, $this->cacheTtl(), fn (): array => $this->read($key));

        return new EventSettings($overrides['enabled'], $overrides['track_causer']);
    }

    public function set(string $key, ?bool $enabled, ?bool $trackCauser): void
    {
        $now = now();

        $this->table()->upsert(
            [['event_key' => $key, 'enabled' => $enabled, 'track_causer' => $trackCauser, 'created_at' => $now, 'updated_at' => $now]],
            ['event_key'],
            ['enabled', 'track_causer', 'updated_at'],
        );

        $this->cache()->forget(self::CACHE_PREFIX.$key);
    }

    public function reset(string $key): void
    {
        $this->table()->where('event_key', $key)->delete();

        $this->cache()->forget(self::CACHE_PREFIX.$key);
    }

    /**
     * The event's overrides as stored, with no row meaning no overrides.
     *
     * @return array{enabled: ?bool, track_causer: ?bool}
     */
    private function read(string $key): array
    {
        $row = $this->table()->where('event_key', $key)->first(['enabled', 'track_causer']);

        return [
            'enabled' => self::nullableBool($row?->enabled),
            'track_causer' => self::nullableBool($row?->track_causer),
        ];
    }

    /**
     * A stored boolean, which some databases return as 0 or 1, or null for no override.
     */
    private static function nullableBool(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }

    private function table(): Builder
    {
        return DB::connection(config('activitylog.database_connection'))->table(self::TABLE);
    }

    private function cache(): Cache
    {
        return CacheManager::store(ConfigDefaults::read('settings.cache_store'));
    }

    private function cacheTtl(): int
    {
        return ConfigDefaults::read('settings.cache_ttl');
    }
}
