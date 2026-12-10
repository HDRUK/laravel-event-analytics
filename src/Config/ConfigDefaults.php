<?php

namespace Hdruk\EventAnalytics\Config;

use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Gates\ConfigTrackingGate;
use Hdruk\EventAnalytics\Settings\ConfigEventSettingsRepository;
use Illuminate\Support\Arr;

/**
 * The package's hard-coded defaults: the stub's value for every key, with env variables unset.
 *
 * A key missing from a project's published config takes its value from here, so every config read
 * goes through read(). `config_version` has no default (missing means unpublished), and neither
 * has `events` (missing means no events). Keep this in step with config/event-analytics.php: a
 * test fails when they differ.
 *
 * The values are hard-coded rather than read from the stub because the stub calls env(): its
 * values would depend on the project's environment, and would change once `config:cache` stops
 * .env being loaded. A default must be the same in every project.
 */
final class ConfigDefaults
{
    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        return [
            'global' => [
                'driver' => ConfigTrackingGate::class,
                'tracking_enabled' => true,
                'attribution_enabled' => true,
                'pennant' => [
                    'tracking_flag' => 'event-analytics-tracking',
                    'attribution_flag' => 'event-analytics-attribution',
                ],
            ],
            'settings' => [
                'driver' => ConfigEventSettingsRepository::class,
                'cache_store' => null,
                'cache_ttl' => 300,
            ],
            'strict' => null,
            'write_mode' => WriteMode::Sync,
            'queue' => ['connection' => null, 'name' => null],
            'max_properties_bytes' => 2000,
            'http' => [
                'guard' => null,
                'user_resolver' => null,
                'rate_limit_per_minute' => 60,
                'max_body_bytes' => 8192,
                'max_json_depth' => 8,
                'sanitiser' => null,
                'routes' => [
                    'tracked_events' => [
                        'enabled' => true,
                        'prefix' => 'api/',
                        'path' => 'tracked_events',
                        'name' => 'api.tracked_events.store',
                        'middleware' => ['api'],
                    ],
                    'schemas' => [
                        'enabled' => false,
                        'prefix' => 'api/',
                        'path' => 'tracked_events/schemas',
                        'name' => 'api.tracked_events.schemas',
                        'middleware' => ['api'],
                        'token' => null,
                    ],
                ],
            ],
            'subjects' => null,
        ];
    }

    /**
     * The default for a key, in dot notation. `events` defaults to no events. It is handled here,
     * not in all(), because the stub's `events` are starter events rather than a default, and
     * all() mirrors the stub.
     */
    private static function get(string $key): mixed
    {
        return $key === 'events' ? [] : Arr::get(self::all(), $key);
    }

    /**
     * The project's value for a key, in dot notation, or the default when the key is missing.
     * A key present with a null value is the project's value, not a missing key.
     */
    public static function read(string $key): mixed
    {
        $config = config('event-analytics');

        return is_array($config) && Arr::has($config, $key) ? Arr::get($config, $key) : self::get($key);
    }

    /**
     * read() for a key validation guarantees is an integer of 1 or more, typed as one. Call it
     * only after the config is validated: the max() and the fallback only narrow the type.
     *
     * @return positive-int
     */
    public static function positiveInt(string $key): int
    {
        $value = self::read($key);

        return is_int($value) ? max(1, $value) : 1;
    }
}
