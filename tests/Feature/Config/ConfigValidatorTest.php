<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Config;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Gates\ConfigTrackingGate;
use Hdruk\EventAnalytics\Gates\PennantTrackingGate;
use Hdruk\EventAnalytics\Schemas\EmptySchema;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Settings\ConfigEventSettingsRepository;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\ClassSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomPennantGate;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomSanitiser;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomSettingsRepository;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomTrackingGate;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\IntSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\NotAContract;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\PureSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\SubjectWithoutContract;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConfigValidatorTest extends TestCase
{
    private const SENTINEL = 'SENTINEL-VALUE-7f3a';

    private const UNPUBLISHED = 'The event-analytics config is not published: run php artisan vendor:publish --tag=event-analytics-config.';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string, 1: mixed, 2: string}>
     */
    public static function invalidValues(): iterable
    {
        $bool = 'must be true or false.';
        $int1 = 'must be an integer of 1 or more.';
        $nes = 'must be a non-empty string.';
        $nullableNes = 'must be null or a non-empty string.';

        $cases = [
            'config_version' => [[0, -1, '1', 1.0, null], $int1],
            'global.driver' => [[self::SENTINEL, NotAContract::class, ConfigEventSettingsRepository::class, null, ''], 'must name a class implementing '.TrackingGate::class.'.'],
            'global.tracking_enabled' => [[1, 0, 'true', 'yes', '', null], $bool],
            'global.attribution_enabled' => [[1, 'false', '', null], $bool],
            'global.pennant.tracking_flag' => [['', null, 5], $nes],
            'global.pennant.attribution_flag' => [['', null, false], $nes],
            'settings.driver' => [[self::SENTINEL, NotAContract::class, ConfigTrackingGate::class, null], 'must name a class implementing '.EventSettingsRepository::class.'.'],
            'settings.cache_store' => [['', 5, false], $nullableNes],
            'settings.cache_ttl' => [[-1, '300', 1.5, null], 'must be an integer of 0 or more.'],
            'strict' => [[1, 'true', ''], 'must be true, false or null.'],
            'write_mode' => [['sync', null, Channel::Server], 'must be a WriteMode case.'],
            'queue.connection' => [['', 5], $nullableNes],
            'queue.name' => [['', true], $nullableNes],
            'max_properties_bytes' => [[0, '2000', 2.5, null], $int1],
            'http.guard' => [['', 5], $nullableNes],
            'http.user_resolver' => [[self::SENTINEL, NotAContract::class, ''], 'must be null or name a class implementing '.ResolvesTrackingUser::class.'.'],
            'http.rate_limit_per_minute' => [[0, '60', null], $int1],
            'http.max_body_bytes' => [[0, '8192'], $int1],
            'http.max_json_depth' => [[0, 8.0], $int1],
            'http.sanitiser' => [[self::SENTINEL, NotAContract::class], 'must be null or name a class implementing '.SanitisesInput::class.'.'],
            'subjects' => [[self::SENTINEL, NotAContract::class, ClassSubject::class, IntSubject::class, PureSubject::class, SubjectWithoutContract::class, ''], 'must be null or name a string-backed enum implementing '.TrackableSubject::class.'.'],
            'events' => [[self::SENTINEL, null], 'must be an array.'],
        ];

        foreach (['tracked_events', 'schemas'] as $route) {
            $key = "http.routes.$route";
            $cases += [
                "$key.enabled" => [[1, 'true', null], $bool],
                "$key.prefix" => [['api public', 'api.public', '<x>', "api\n", null, 5], 'must be a string of letters, digits, _, - and / only (it may be empty).'],
                "$key.path" => [['', 'tracked events', 'a.b', "tracked_events\n", null], 'must be a non-empty string of letters, digits, _, - and / only.'],
                "$key.name" => [['', 'a b', 'a/b', "a.b\n", null], 'must be a non-empty string of letters, digits, _, - and . only.'],
                "$key.middleware" => [['api', [''], [5], null], 'must be an array of non-empty strings.'],
            ];
        }
        $cases['http.routes.schemas.token'] = [[5, true, []], 'must be null or a string.'];

        foreach ($cases as $key => [$values, $expected]) {
            foreach ($values as $index => $value) {
                yield "$key #$index" => [$key, $value, "$key $expected"];
            }
        }
    }

    #[DataProvider('invalidValues')]
    public function test_each_invalid_value_is_one_problem_naming_the_key_and_the_expected_type(string $key, mixed $value, string $expected): void
    {
        $config = self::stub();
        Arr::set($config, $key, $value);

        $this->assertSame([$expected], $this->validator()->problems($config));
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed, 2: string}>
     */
    public static function invalidEventValues(): iterable
    {
        $bool = 'must be true or false.';
        $nullableNes = 'must be null or a non-empty string.';

        $cases = [
            'schema' => [[self::SENTINEL, NotAContract::class, Schema::class, null], 'must name a subclass of '.Schema::class.'.'],
            'channel' => [[self::STRING_CHANNEL, null, WriteMode::Sync], 'must be a Channel case.'],
            // An identifier, like the default description: no spaces, capitals or placeholders
            // such as Spatie's :properties.path, which would make the description vary per row.
            'description' => [
                ['', 5, ':properties.path', 'page_viewed_:subject.id', 'Page viewed', 'page viewed', str_repeat('a', 130), "page_viewed\n"],
                'must be null or 1 to 129 lowercase letters, digits or _.',
            ],
            // The stub's subjects is null, so subject_types must be empty; the checks against a
            // subjects enum are in RegistryValidationTest.
            'subject_types' => [['dataset', null, [TrackingSubject::Dataset]], 'must be empty while subjects is null.'],
            'requires_auth' => [[1, 'false', null], $bool],
            'ability' => [['', 5], $nullableNes],
            'enabled' => [[0, 'true', null], $bool],
            'track_causer' => [[1, '', null], $bool],
            'write_mode' => [['queue', Channel::Server], 'must be null or a WriteMode case.'],
            'routes' => [['api.datasets.index', [''], [5], null], 'must be an array of non-empty strings.'],
            'max_properties_bytes' => [[0, '100', 1.5], 'must be null or an integer of 1 or more.'],
        ];

        foreach ($cases as $field => [$values, $expected]) {
            foreach ($values as $index => $value) {
                yield "$field #$index" => [$field, $value, 'event "'.self::STUB_EVENT.'": '.$field.' '.$expected];
            }
        }
    }

    #[DataProvider('invalidEventValues')]
    public function test_each_invalid_event_value_is_one_problem_naming_the_event_and_the_field(string $field, mixed $value, string $expected): void
    {
        $config = self::stub();
        $config['events'][self::STUB_EVENT][$field] = $value;

        $this->assertSame([$expected], $this->validator()->problems($config));
    }

    public function test_an_event_entry_without_a_schema_is_a_problem(): void
    {
        $config = self::stub();
        unset($config['events'][self::STUB_EVENT]['schema']);

        $this->assertSame(['event "'.self::STUB_EVENT.'": schema is required.'], $this->validator()->problems($config));
    }

    public function test_an_event_entry_that_isnt_an_array_is_a_problem(): void
    {
        $config = self::stub();
        $config['events'][self::STUB_EVENT] = EmptySchema::class;

        $this->assertSame(['event "'.self::STUB_EVENT.'" must be an array.'], $this->validator()->problems($config));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function sections(): iterable
    {
        foreach (['global', 'global.pennant', 'settings', 'queue', 'http', 'http.routes', 'http.routes.tracked_events', 'http.routes.schemas'] as $section) {
            yield $section => [$section];
        }
    }

    #[DataProvider('sections')]
    public function test_a_section_that_isnt_an_array_is_one_problem_and_its_keys_are_not_checked(string $section): void
    {
        $config = self::stub();
        Arr::set($config, $section, self::SENTINEL);

        $this->assertSame(["$section must be an array."], $this->validator()->problems($config));
    }

    public function test_a_section_that_isnt_an_array_does_not_stop_later_keys_being_checked(): void
    {
        $config = self::stub();
        $config['global'] = self::SENTINEL;
        $config['write_mode'] = 'sync';

        $this->assertSame(
            ['global must be an array.', 'write_mode must be a WriteMode case.'],
            $this->validator()->problems($config),
        );
    }

    public function test_messages_never_include_the_value(): void
    {
        $config = self::stub();
        foreach (['global.driver', 'global.tracking_enabled', 'settings.cache_ttl', 'strict', 'write_mode', 'http.user_resolver', 'subjects'] as $key) {
            Arr::set($config, $key, self::SENTINEL);
        }
        // A string sentinel is a valid flag name and route path, so these get it inside an array.
        $config['global']['pennant']['tracking_flag'] = [self::SENTINEL];
        $config['http']['routes']['tracked_events']['path'] = [self::SENTINEL];
        $config['http']['routes']['schemas']['token'] = [self::SENTINEL];
        $config['events'][self::STUB_EVENT]['channel'] = self::SENTINEL;
        $config['events'][self::STUB_EVENT]['description'] = [self::SENTINEL];

        $problems = $this->validator()->problems($config);

        $this->assertCount(12, $problems);
        foreach ($problems as $problem) {
            $this->assertStringNotContainsString(self::SENTINEL, $problem);
        }
    }

    public function test_problems_are_listed_top_level_keys_first_in_stub_order_then_events_in_config_order(): void
    {
        $config = self::stub();
        $config['events'] = ['b.second' => ['schema' => EmptySchema::class, 'enabled' => 1]] + $config['events'];
        $config['events']['a.first'] = ['schema' => EmptySchema::class, 'channel' => 'server'];
        $config['http']['guard'] = '';
        $config['global']['driver'] = NotAContract::class;

        $this->assertSame([
            'global.driver must name a class implementing '.TrackingGate::class.'.',
            'http.guard must be null or a non-empty string.',
            'event "b.second": enabled must be true or false.',
            'event "a.first": channel must be a Channel case.',
        ], $this->validator()->problems($config));
    }

    public function test_keys_that_look_like_message_placeholders_are_reported_as_written(): void
    {
        // Keys come from the project's config: placeholder-like text in them must not be replaced.
        $config = self::stub();
        $config['events'] = [':event.:field' => ['schema' => EmptySchema::class, 'enabled' => 1, ':key' => true]];
        $config['global'][':expected'] = true;

        $validator = $this->validator();

        $this->assertSame([
            'event ":event.:field": the key must be log_name.event, each part 1 to 64 lowercase letters, digits or _.',
            'event ":event.:field": enabled must be true or false.',
        ], $validator->problems($config));
        $this->assertSame([
            'Unknown key global.:expected: it is ignored.',
            'event ":event.:field": unknown key :key: it is ignored.',
        ], $validator->notices($config));
    }

    /**
     * @return iterable<string, array{0: class-string}>
     */
    public static function pennantGates(): iterable
    {
        yield 'PennantTrackingGate' => [PennantTrackingGate::class];
        yield 'a subclass' => [CustomPennantGate::class];
    }

    #[DataProvider('pennantGates')]
    public function test_a_pennant_gate_without_laravel_pennant_installed_is_a_problem(string $gate): void
    {
        $config = self::stub();
        $config['global']['driver'] = $gate;

        $this->assertSame(
            ['global.driver needs laravel/pennant, which is not installed.'],
            $this->validator(pennantInstalled: false)->problems($config),
        );
    }

    public function test_a_driver_that_isnt_a_gate_names_the_interface_even_without_laravel_pennant(): void
    {
        // The Pennant check applies only to a valid gate class: anything else is the wrong class.
        $config = self::stub();
        $config['global']['driver'] = NotAContract::class;

        $this->assertSame(
            ['global.driver must name a class implementing '.TrackingGate::class.'.'],
            $this->validator(pennantInstalled: false)->problems($config),
        );
    }

    public function test_a_gate_other_than_pennants_needs_no_laravel_pennant(): void
    {
        $config = self::stub();
        $config['global']['driver'] = ConfigTrackingGate::class;

        $this->assertSame([], $this->validator(pennantInstalled: false)->problems($config));
    }

    public function test_an_unpublished_config_is_one_problem_naming_vendor_publish(): void
    {
        $validator = $this->validator();

        $this->assertSame([self::UNPUBLISHED], $validator->problems(null));
        $this->assertSame([self::UNPUBLISHED], $validator->problems([]));
        $this->assertSame([self::UNPUBLISHED], $validator->problems(Arr::except(self::stub(), 'config_version')));
    }

    public function test_unknown_keys_are_not_problems_and_are_listed_as_notices(): void
    {
        $config = self::stub();
        $config['tracking'] = true;
        $config['global']['enabled'] = true;
        $config['global']['pennant']['flag'] = 'x';
        $config['http']['routes']['clicks'] = [];
        $config['http']['routes']['schemas']['secret'] = 'x';
        $config['events'][self::STUB_EVENT]['schemas'] = [];

        $validator = $this->validator();

        $this->assertSame([], $validator->problems($config));
        // Each section's unknown keys follow its known keys, walked in stub order; events come last.
        $this->assertSame([
            'Unknown key global.pennant.flag: it is ignored.',
            'Unknown key global.enabled: it is ignored.',
            'Unknown key http.routes.schemas.secret: it is ignored.',
            'Unknown key http.routes.clicks: it is ignored.',
            'Unknown key tracking: it is ignored.',
            'event "'.self::STUB_EVENT.'": unknown key schemas: it is ignored.',
        ], $validator->notices($config));
    }

    public function test_missing_keys_are_not_problems_and_are_listed_as_notices(): void
    {
        $config = self::stub();
        Arr::forget($config, ['max_properties_bytes', 'http', 'global.pennant.attribution_flag', 'events']);

        $validator = $this->validator();

        $this->assertSame([], $validator->problems($config));
        $this->assertSame([
            'global.pennant.attribution_flag is missing: the package default is used.',
            'max_properties_bytes is missing: the package default is used.',
            'http is missing: the package default is used.',
            'events is missing: no events are tracked.',
        ], $validator->notices($config));
    }

    public function test_a_lower_config_version_is_a_notice_not_a_problem(): void
    {
        $config = self::stub();
        $config['config_version'] = 1;
        $validator = $this->validator(currentVersion: 2);

        $this->assertSame([], $validator->problems($config));
        $this->assertSame(
            ['config_version is lower than the package\'s config version (2): copy in the changes listed under "Upgrading: config changes" in the CHANGELOG, then set config_version to 2.'],
            $validator->notices($config),
        );
    }

    public function test_a_higher_config_version_is_a_notice_not_a_problem(): void
    {
        $config = self::stub();
        $config['config_version'] = 3;
        $validator = $this->validator(currentVersion: 2);

        $this->assertSame([], $validator->problems($config));
        $this->assertSame(
            ['config_version is higher than the package\'s config version (2), for example after a rollback: remove the changes made for the newer release, then set config_version to 2.'],
            $validator->notices($config),
        );
    }

    public function test_the_package_config_version_matches_the_stub(): void
    {
        // A release that changes the stub raises its config_version; the constant must follow, or
        // --validate would report every up-to-date project as mismatched.
        $this->assertSame(self::stub()['config_version'], ConfigValidator::CONFIG_VERSION);
    }

    public function test_by_default_the_validator_compares_against_the_package_config_version(): void
    {
        // One version ahead, because version 1 has no lower valid version.
        $current = ConfigValidator::CONFIG_VERSION;
        $config = self::stub();
        $config['config_version'] = $current + 1;

        $this->assertSame(
            ["config_version is higher than the package's config version ($current), for example after a rollback: remove the changes made for the newer release, then set config_version to $current."],
            (new ConfigValidator)->notices($config),
        );
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function invalidVersions(): iterable
    {
        yield 'a numeric string' => ['1'];
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'null' => [null];
        yield 'a float' => [2.0];
    }

    #[DataProvider('invalidVersions')]
    public function test_an_invalid_config_version_is_one_problem_and_no_version_notice(mixed $version): void
    {
        $config = self::stub();
        $config['config_version'] = $version;
        $validator = $this->validator();

        $this->assertSame(['config_version must be an integer of 1 or more.'], $validator->problems($config));
        $this->assertSame([], $validator->notices($config));
    }

    public function test_route_problems_cover_only_the_route_keys(): void
    {
        $config = self::stub();
        $config['events'][self::STUB_EVENT]['channel'] = self::STRING_CHANNEL;
        $config['global']['driver'] = NotAContract::class;
        $validator = $this->validator();

        $this->assertSame([], $validator->routeProblems($config));

        $config['http']['routes']['schemas']['name'] = 'bad name';
        $this->assertSame(
            ['http.routes.schemas.name must be a non-empty string of letters, digits, _, - and . only.'],
            $validator->routeProblems($config),
        );

        $config['http'] = self::SENTINEL;
        $this->assertSame(['http must be an array.'], $validator->routeProblems($config));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_stub_has_no_problems_and_no_notices(): void
    {
        // Built without a version, as in production: the stub's version is the package's.
        $validator = new ConfigValidator;

        $this->assertSame([], $validator->problems(self::stub()));
        $this->assertSame([], $validator->notices(self::stub()));
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed}>
     */
    public static function validValues(): iterable
    {
        $cases = [
            'config_version' => [1, 7],
            'global.driver' => [ConfigTrackingGate::class, PennantTrackingGate::class, CustomPennantGate::class, CustomTrackingGate::class],
            'global.tracking_enabled' => [true, false],
            'global.attribution_enabled' => [true, false],
            'global.pennant.tracking_flag' => ['EventAnalyticsTracking'],
            'settings.driver' => [ConfigEventSettingsRepository::class, CustomSettingsRepository::class],
            'settings.cache_store' => [null, 'array'],
            'settings.cache_ttl' => [0, 300],
            'strict' => [null, true, false],
            'write_mode' => [WriteMode::Sync, WriteMode::Defer, WriteMode::Queue],
            'queue.connection' => [null, 'redis'],
            'queue.name' => [null, 'tracking'],
            'max_properties_bytes' => [1, 50000],
            'http.guard' => [null, 'api'],
            'http.user_resolver' => [null, CustomUserResolver::class],
            'http.rate_limit_per_minute' => [1],
            'http.max_body_bytes' => [1],
            'http.max_json_depth' => [1],
            'http.sanitiser' => [null, CustomSanitiser::class],
            'http.routes.tracked_events.enabled' => [true, false],
            'http.routes.tracked_events.prefix' => ['', 'analytics/api', 'a_b-c/d'],
            'http.routes.tracked_events.path' => ['tracked_events', 'a/b-c_d'],
            'http.routes.tracked_events.name' => ['analytics.tracked_events.store', 'a_b-c'],
            'http.routes.tracked_events.middleware' => [[], ['api', 'auth:sanctum', 'throttle:60,1']],
            'http.routes.schemas.token' => [null, '', 'any string, even with spaces'],
            'subjects' => [null, TrackingSubject::class],
            'events' => [[]],
        ];

        foreach ($cases as $key => $values) {
            foreach ($values as $index => $value) {
                yield "$key #$index" => [$key, $value];
            }
        }
    }

    #[DataProvider('validValues')]
    public function test_each_valid_value_is_accepted(string $key, mixed $value): void
    {
        $config = self::stub();
        Arr::set($config, $key, $value);

        $this->assertSame([], $this->validator()->problems($config));
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed}>
     */
    public static function validEventValues(): iterable
    {
        $cases = [
            'channel' => [Channel::Interaction, Channel::Server],
            'description' => [null, 'page_opened', 'a', str_repeat('a', 129), 'dataset_v2_opened'],
            'subject_types' => [[]],
            'requires_auth' => [true, false],
            'ability' => [null, 'view'],
            'enabled' => [true, false],
            'track_causer' => [true, false],
            'write_mode' => [null, WriteMode::Queue],
            'routes' => [[], ['api.datasets.*']],
            'max_properties_bytes' => [null, 1, 100000],
        ];

        foreach ($cases as $field => $values) {
            foreach ($values as $index => $value) {
                yield "$field #$index" => [$field, $value];
            }
        }
    }

    #[DataProvider('validEventValues')]
    public function test_each_valid_event_value_is_accepted(string $field, mixed $value): void
    {
        $config = self::stub();
        $config['events'][self::STUB_EVENT][$field] = $value;

        $this->assertSame([], $this->validator()->problems($config));
    }

    public function test_an_event_entry_needs_only_a_schema(): void
    {
        $config = self::stub();
        $config['events'] = [self::STUB_EVENT => ['schema' => EmptySchema::class]];

        $validator = $this->validator();

        $this->assertSame([], $validator->problems($config));
        $this->assertSame([], $validator->notices($config));
    }

    private function validator(int $currentVersion = ConfigValidator::CONFIG_VERSION, bool $pennantInstalled = true): ConfigValidator
    {
        return new ConfigValidator($currentVersion, fn (): bool => $pennantInstalled);
    }
}
