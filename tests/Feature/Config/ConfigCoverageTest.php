<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Config;

use Hdruk\EventAnalytics\Tests\Feature\RouteRegistrationTest;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Support\Arr;

/**
 * Every configurable key needs a test proving that changing it changes behaviour. This test fails
 * when a config key has no entry below, so a key can't be added without one.
 *
 * Each entry lists the tests that prove the key's behaviour, or 'pending' while the behaviour
 * isn't built yet. Once the build is complete, set PENDING_ALLOWED to false: from then on a
 * pending entry fails.
 */
final class ConfigCoverageTest extends TestCase
{
    private const PENDING_ALLOWED = true;

    private const PENDING = 'pending';

    /**
     * Config key => the tests that prove its behaviour ('Class::method'), or 'pending'.
     * Per-event keys are listed as `events.*.<field>`.
     *
     * @return array<string, list<string>|'pending'>
     */
    public static function coverage(): array
    {
        $routes = RouteRegistrationTest::class;

        return [
            'config_version' => [
                LazyValidationTest::class.'::test_an_unpublished_config_throws_on_use_naming_vendor_publish_and_logs_nothing',
                LazyValidationTest::class.'::test_a_config_version_mismatch_neither_blocks_tracking_nor_logs',
                ConfigValidatorTest::class.'::test_a_lower_config_version_is_a_notice_not_a_problem',
                ConfigValidatorTest::class.'::test_a_higher_config_version_is_a_notice_not_a_problem',
            ],
            'global.driver' => self::PENDING,
            'global.tracking_enabled' => self::PENDING,
            'global.attribution_enabled' => self::PENDING,
            'global.pennant.tracking_flag' => self::PENDING,
            'global.pennant.attribution_flag' => self::PENDING,
            'settings.driver' => self::PENDING,
            'settings.cache_store' => self::PENDING,
            'settings.cache_ttl' => self::PENDING,
            'strict' => self::PENDING,
            'write_mode' => self::PENDING,
            'queue.connection' => self::PENDING,
            'queue.name' => self::PENDING,
            'max_properties_bytes' => self::PENDING,
            'http.guard' => self::PENDING,
            'http.user_resolver' => self::PENDING,
            'http.rate_limit_per_minute' => self::PENDING,
            'http.max_body_bytes' => self::PENDING,
            'http.max_json_depth' => self::PENDING,
            'http.sanitiser' => self::PENDING,
            'http.routes.tracked_events.enabled' => ["$routes::test_a_disabled_route_is_not_registered"],
            'http.routes.tracked_events.prefix' => [
                "$routes::test_a_custom_prefix_path_name_and_middleware_are_used",
                "$routes::test_an_empty_prefix_serves_the_route_from_the_root",
            ],
            'http.routes.tracked_events.path' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            'http.routes.tracked_events.name' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            // The configured middleware must also be shown to run, after the package's own
            // tracking-enabled check, once the endpoint exists.
            'http.routes.tracked_events.middleware' => self::PENDING,
            'http.routes.schemas.enabled' => [
                "$routes::test_the_schema_route_is_off_by_default",
                "$routes::test_both_routes_are_registered_when_enabled",
            ],
            'http.routes.schemas.prefix' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            'http.routes.schemas.path' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            'http.routes.schemas.name' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            'http.routes.schemas.middleware' => self::PENDING,
            'http.routes.schemas.token' => self::PENDING,
            'subjects' => self::PENDING,
            'events' => self::PENDING,
            'events.*.schema' => self::PENDING,
            'events.*.channel' => self::PENDING,
            'events.*.description' => self::PENDING,
            'events.*.subject_types' => self::PENDING,
            'events.*.requires_auth' => self::PENDING,
            'events.*.ability' => self::PENDING,
            'events.*.enabled' => self::PENDING,
            'events.*.track_causer' => self::PENDING,
            'events.*.write_mode' => self::PENDING,
            'events.*.routes' => self::PENDING,
            'events.*.max_properties_bytes' => self::PENDING,
        ];
    }

    public function test_every_config_key_has_a_coverage_entry(): void
    {
        $this->assertSame([], array_values(array_diff(self::configKeys(), array_keys(self::coverage()))));
    }

    public function test_every_coverage_entry_names_a_config_key(): void
    {
        $this->assertSame([], array_values(array_diff(array_keys(self::coverage()), self::configKeys())));
    }

    public function test_every_listed_test_exists(): void
    {
        $missing = [];

        foreach (self::coverage() as $tests) {
            foreach ($tests === self::PENDING ? [] : $tests as $test) {
                [$class, $method] = explode('::', $test);

                if (! method_exists($class, $method)) {
                    $missing[] = $test;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_no_entry_is_pending_once_the_build_is_complete(): void
    {
        $pending = array_keys(array_filter(self::coverage(), fn ($tests) => $tests === self::PENDING));

        $this->assertSame([], self::PENDING_ALLOWED ? [] : $pending);
    }

    public function test_the_per_event_keys_are_read_from_the_stubs_reference_entry(): void
    {
        // Guards the parsing below: if the reference entry's format changes, this fails rather
        // than silently finding no per-event keys.
        $this->assertSame(
            ['schema', 'channel', 'description', 'subject_types', 'requires_auth', 'ability', 'enabled', 'track_causer', 'write_mode', 'routes', 'max_properties_bytes'],
            self::perEventKeys(),
        );
    }

    /**
     * Every key in the stub (the default event entries under `events` are data, not settings),
     * plus every per-event key as `events.*.<field>`.
     *
     * @return list<string>
     */
    private static function configKeys(): array
    {
        $keys = self::flatten(Arr::except(self::stub(), 'events'));
        $keys[] = 'events';

        foreach (self::perEventKeys() as $field) {
            $keys[] = "events.*.$field";
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private static function flatten(array $config, string $prefix = ''): array
    {
        $keys = [];

        foreach ($config as $key => $value) {
            // A section is an associative array; a list (e.g. `middleware`) is a single value.
            if (is_array($value) && ! array_is_list($value)) {
                array_push($keys, ...self::flatten($value, "$prefix$key."));
            } else {
                $keys[] = $prefix.$key;
            }
        }

        return $keys;
    }

    /**
     * The per-event keys in the stub's commented reference entry under `events`.
     *
     * @return list<string>
     */
    private static function perEventKeys(): array
    {
        $stub = (string) file_get_contents(self::STUB);
        preg_match("/'log_name\\.event' => \\[\n(.*?)\n\\s*\\/\\/ \\],/s", $stub, $entry);
        preg_match_all("/^\\s*\\/\\/\\s+'([a-z_]+)' =>/m", $entry[1] ?? '', $fields);

        return $fields[1];
    }
}
