<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Config;

use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Tests\Feature\DriverBindingTest;
use Hdruk\EventAnalytics\Tests\Feature\Gates\ConfigTrackingGateTest;
use Hdruk\EventAnalytics\Tests\Feature\Gates\PennantTrackingGateTest;
use Hdruk\EventAnalytics\Tests\Feature\Http\CheckOrderTest;
use Hdruk\EventAnalytics\Tests\Feature\Http\EnvelopeTest;
use Hdruk\EventAnalytics\Tests\Feature\Http\InputHardeningTest;
use Hdruk\EventAnalytics\Tests\Feature\Http\RateLimitTest;
use Hdruk\EventAnalytics\Tests\Feature\Http\SchemaRouteTest;
use Hdruk\EventAnalytics\Tests\Feature\Http\TrackingOffTest;
use Hdruk\EventAnalytics\Tests\Feature\Registry\EventRegistryTest;
use Hdruk\EventAnalytics\Tests\Feature\RouteRegistrationTest;
use Hdruk\EventAnalytics\Tests\Feature\Settings\DatabaseEventSettingsRepositoryTest;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\CauserTest;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\EntryPointsTest;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\InvalidInputTest;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\RowFormatTest;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\SwitchPrecedenceTest;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\VerbMethodsTest;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\WriteErrorTest;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\WriteModeTest;
use Hdruk\EventAnalytics\Tests\Feature\Writing\DeferredWritesTest;
use Hdruk\EventAnalytics\Tests\Feature\Writing\QueuedWritesTest;
use Hdruk\EventAnalytics\Tests\Feature\Writing\WriteModeParityTest;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionProperty;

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
        $registry = EventRegistryTest::class;
        $drivers = DriverBindingTest::class;
        $configGate = ConfigTrackingGateTest::class;
        $pennantGate = PennantTrackingGateTest::class;
        $databaseSettings = DatabaseEventSettingsRepositoryTest::class;
        $switches = SwitchPrecedenceTest::class;
        $input = InvalidInputTest::class;
        $verbs = VerbMethodsTest::class;
        $entryPoints = EntryPointsTest::class;
        $causer = CauserTest::class;
        $rows = RowFormatTest::class;
        $writeErrors = WriteErrorTest::class;
        $writeModes = WriteModeTest::class;
        $deferred = DeferredWritesTest::class;
        $queued = QueuedWritesTest::class;
        $parity = WriteModeParityTest::class;
        $hardening = InputHardeningTest::class;
        $envelope = EnvelopeTest::class;
        $checks = CheckOrderTest::class;
        $limits = RateLimitTest::class;
        $off = TrackingOffTest::class;
        $schemaRoute = SchemaRouteTest::class;

        return [
            'config_version' => [
                LazyValidationTest::class.'::test_an_unpublished_config_throws_on_use_naming_vendor_publish_and_logs_nothing',
                LazyValidationTest::class.'::test_a_config_version_mismatch_neither_blocks_tracking_nor_logs',
                ConfigValidatorTest::class.'::test_a_lower_config_version_is_a_notice_not_a_problem',
                ConfigValidatorTest::class.'::test_a_higher_config_version_is_a_notice_not_a_problem',
            ],
            'global.driver' => [
                "$drivers::test_the_configured_driver_class_is_resolved_from_the_container",
                "$drivers::test_missing_driver_keys_use_the_default_drivers",
                "$switches::test_each_row_of_the_truth_table_with_the_pennant_gate",
                "$switches::test_a_gate_error_skips_the_event_and_reports_it_without_writing",
            ],
            'global.tracking_enabled' => [
                "$configGate::test_the_switches_are_the_configured_values",
                "$configGate::test_missing_switches_take_their_default_of_on",
                "$switches::test_each_row_of_the_truth_table_with_the_config_gate",
                "$switches::test_tracking_switched_off_skips_before_validating_so_invalid_properties_never_throw",
            ],
            'global.attribution_enabled' => [
                "$configGate::test_the_switches_are_the_configured_values",
                "$configGate::test_missing_switches_take_their_default_of_on",
                "$switches::test_each_row_of_the_truth_table_with_the_config_gate",
                "$causer::test_attribution_off_drops_a_causer_given_as_an_option",
            ],
            'global.pennant.tracking_flag' => [
                "$pennantGate::test_the_switches_are_the_configured_flags_defined_in_code",
                "$pennantGate::test_a_flag_neither_defined_nor_stored_is_a_driver_error_naming_its_config_key",
                "$switches::test_each_row_of_the_truth_table_with_the_pennant_gate",
            ],
            'global.pennant.attribution_flag' => [
                "$pennantGate::test_the_switches_are_the_configured_flags_defined_in_code",
                "$pennantGate::test_a_flag_neither_defined_nor_stored_is_a_driver_error_naming_its_config_key",
                "$switches::test_each_row_of_the_truth_table_with_the_pennant_gate",
            ],
            'settings.driver' => [
                "$drivers::test_the_configured_driver_class_is_resolved_from_the_container",
                "$drivers::test_missing_driver_keys_use_the_default_drivers",
                "$switches::test_an_override_disables_an_event_the_config_enables",
                "$switches::test_a_settings_driver_error_skips_the_event_and_reports_it",
            ],
            'settings.cache_store' => [
                "$databaseSettings::test_reads_are_cached_in_the_configured_store",
                "$databaseSettings::test_a_null_cache_store_uses_the_default_store",
            ],
            'settings.cache_ttl' => [
                "$databaseSettings::test_a_cached_read_expires_after_the_cache_ttl",
                "$databaseSettings::test_a_cache_ttl_of_zero_turns_the_cache_off",
            ],
            'strict' => [
                "$input::test_strict_mode_defaults_to_on_in_local_and_testing_and_off_elsewhere",
                "$input::test_strict_mode_set_to_false_never_throws_for_bad_input_even_in_testing",
                "$input::test_an_unknown_event_throws_in_strict_mode",
                "$writeErrors::test_a_write_error_in_strict_mode_chains_the_cause_only_in_local_and_testing",
            ],
            'write_mode' => [
                "$writeModes::test_sync_writes_the_row_during_the_call",
                "$writeModes::test_the_global_mode_gives_its_status",
                "$deferred::test_the_row_is_written_after_the_response_not_during_the_request",
                "$queued::test_a_queued_call_returns_queued_and_writes_nothing_until_a_worker_runs",
                "$parity::test_a_request_ending_4xx_or_5xx_after_tracking_gives_the_same_rows_in_every_mode",
            ],
            'queue.connection' => ["$queued::test_the_job_goes_on_the_configured_connection_and_queue"],
            'queue.name' => ["$queued::test_the_job_goes_on_the_configured_connection_and_queue"],
            'max_properties_bytes' => [
                "$input::test_properties_over_the_global_size_limit_fail_on_properties",
                "$input::test_properties_over_the_size_limit_throw_in_strict_mode",
            ],
            'http.guard' => ["$causer::test_the_default_resolver_reads_the_configured_guard"],
            'http.user_resolver' => [
                "$causer::test_the_configured_user_resolver_replaces_the_default",
                "$causer::test_the_resolver_binding_uses_the_default_when_none_is_configured",
            ],
            'http.rate_limit_per_minute' => [
                "$limits::test_the_request_after_the_limit_gets_429",
                "$limits::test_the_limit_resets_after_a_minute",
            ],
            'http.max_body_bytes' => [
                "$hardening::test_a_content_length_over_the_cap_gets_413_before_the_body_is_read",
                "$hardening::test_a_body_exactly_at_the_cap_is_accepted",
            ],
            'http.max_json_depth' => [
                "$hardening::test_json_one_level_deeper_than_the_limit_gets_422",
                "$hardening::test_json_exactly_at_the_depth_limit_is_accepted",
            ],
            'http.sanitiser' => [
                "$hardening::test_a_product_sanitiser_replaces_the_default",
                "$hardening::test_control_bidi_and_invisible_characters_are_removed_before_validation",
            ],
            'http.routes.tracked_events.enabled' => ["$routes::test_a_disabled_route_is_not_registered"],
            'http.routes.tracked_events.prefix' => [
                "$routes::test_a_custom_prefix_path_name_and_middleware_are_used",
                "$routes::test_an_empty_prefix_serves_the_route_from_the_root",
            ],
            'http.routes.tracked_events.path' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            'http.routes.tracked_events.name' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            // The configured middleware must also be shown to run, after the package's own
            // tracking-enabled check, once the endpoint exists.
            'http.routes.tracked_events.middleware' => [
                "$routes::test_a_custom_prefix_path_name_and_middleware_are_used",
                "$off::test_the_check_runs_before_the_configured_middleware",
            ],
            'http.routes.schemas.enabled' => [
                "$routes::test_the_schema_route_is_off_by_default",
                "$routes::test_both_routes_are_registered_when_enabled",
                "$off::test_the_schema_route_is_absent_while_disabled",
            ],
            'http.routes.schemas.prefix' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            'http.routes.schemas.path' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            'http.routes.schemas.name' => ["$routes::test_a_custom_prefix_path_name_and_middleware_are_used"],
            // As for the tracked-events route, after the package's own checks: here the token too.
            'http.routes.schemas.middleware' => [
                "$routes::test_a_custom_prefix_path_name_and_middleware_are_used",
                "$schemaRoute::test_the_token_is_checked_before_the_configured_middleware",
            ],
            'http.routes.schemas.token' => [
                "$schemaRoute::test_a_missing_or_wrong_token_gets_the_404_and_nothing_is_reported",
                "$schemaRoute::test_the_token_is_read_from_the_config_not_the_environment",
                "$schemaRoute::test_the_enabled_interaction_events_are_listed_in_config_order",
            ],
            'subjects' => [
                "$entryPoints::test_a_valid_call_writes_its_event_with_the_subject_and_the_signed_in_causer",
                "$entryPoints::test_a_subject_of_the_wrong_class_fails_for_a_verb_only",
                "$entryPoints::test_any_subject_fails_for_a_verb_only_when_subjects_is_null",
                "$envelope::test_a_subject_type_the_event_does_not_allow_gets_422",
                "$envelope::test_a_subject_is_resolved_by_its_route_key_from_an_integer_or_string_id",
            ],
            'events' => [
                "$registry::test_events_load_from_the_published_config_only_in_config_order",
                "$registry::test_an_event_deleted_from_the_published_config_is_not_registered",
            ],
            'events.*.schema' => [
                "$input::test_invalid_properties_fail_with_each_property_and_message_but_never_a_value",
                "$verbs::test_updated_stores_the_before_and_after_values",
            ],
            'events.*.channel' => ["$registry::test_for_channel_returns_only_that_channels_events_keyed_by_event_key"],
            'events.*.description' => [
                "$rows::test_an_events_own_description_replaces_the_rule",
                "$rows::test_pages_viewed",
            ],
            'events.*.subject_types' => [
                "$envelope::test_a_subject_type_the_event_does_not_allow_gets_422",
                "$envelope::test_a_subject_is_resolved_by_its_route_key_from_an_integer_or_string_id",
            ],
            'events.*.requires_auth' => [
                "$checks::test_signed_out_on_a_requires_auth_event_gets_401_even_for_a_missing_subject",
                "$checks::test_an_anonymous_caller_may_send_an_event_without_requires_auth",
            ],
            'events.*.ability' => [
                "$checks::test_a_failed_ability_on_an_existing_subject_gets_the_same_404_as_a_missing_record",
                "$checks::test_a_failed_ability_with_no_subject_gets_403",
                "$checks::test_a_signed_in_caller_passing_the_ability_on_a_subject_writes_the_row",
            ],
            'events.*.enabled' => [
                "$switches::test_each_row_of_the_truth_table_with_the_config_gate",
                "$switches::test_a_disabled_event_skips_before_validating_so_invalid_properties_never_throw",
            ],
            'events.*.track_causer' => [
                "$switches::test_each_row_of_the_truth_table_with_the_config_gate",
                "$switches::test_an_override_of_track_causer_wins_over_the_config",
            ],
            'events.*.write_mode' => [
                "$writeModes::test_an_events_own_mode_replaces_the_global_one",
                "$parity::test_a_mix_of_modes_in_one_request_writes_every_row_each_at_its_own_time",
            ],
            'events.*.routes' => ["$registry::test_for_route_name_matches_exact_names_and_wildcards_in_registry_order"],
            'events.*.max_properties_bytes' => ["$input::test_an_events_own_size_limit_replaces_the_global_one"],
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

    public function test_the_stubs_per_event_keys_match_the_configurable_event_definition_fields(): void
    {
        // A field added to EventDefinition must also be documented in the stub's reference entry,
        // and so get a coverage entry above.
        $this->assertSame(self::perEventKeys(), self::definitionKeys());
    }

    /**
     * Every key in the stub (the default event entries under `events` are data, not settings),
     * plus every per-event key, from the stub and from EventDefinition, as `events.*.<field>`.
     *
     * @return list<string>
     */
    private static function configKeys(): array
    {
        $keys = self::flatten(Arr::except(self::stub(), 'events'));
        $keys[] = 'events';

        foreach (array_unique([...self::perEventKeys(), ...self::definitionKeys()]) as $field) {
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

                continue;
            }

            $keys[] = $prefix.$key;
        }

        return $keys;
    }

    /**
     * EventDefinition's configurable fields, as config keys: every public property except the
     * ones taken from the event key.
     *
     * @return list<string>
     */
    private static function definitionKeys(): array
    {
        $properties = (new ReflectionClass(EventDefinition::class))->getProperties(ReflectionProperty::IS_PUBLIC);
        $fields = array_map(fn (ReflectionProperty $property): string => Str::snake($property->getName()), $properties);

        return array_values(array_diff($fields, ['key', 'log_name', 'event']));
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
