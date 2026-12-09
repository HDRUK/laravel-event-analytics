<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Config;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Support\Env;

final class ConfigDefaultsTest extends TestCase
{
    /** A value the project sets, which must be kept rather than replaced by the default. */
    private const PROJECT_GUARD = 'project-guard';

    private const ENV_VARIABLES = [
        'EVENT_ANALYTICS_ENABLED',
        'EVENT_ANALYTICS_ATTRIBUTION',
        'EVENT_ANALYTICS_SCHEMA_TOKEN',
    ];

    public function test_the_stub_evaluated_with_env_variables_unset_equals_the_hard_coded_defaults(): void
    {
        foreach (self::ENV_VARIABLES as $name) {
            $this->assertNull(Env::get($name), "$name must be unset for this test");
        }

        // config_version and events have no missing-key default: a missing config_version means
        // the config is unpublished, and a missing events means no events.
        $stub = Arr::except(self::stub(), ['config_version', 'events']);

        $this->assertSame($stub, ConfigDefaults::all());
    }

    public function test_a_key_missing_from_the_published_config_takes_its_default(): void
    {
        $config = self::stub();
        Arr::forget($config, ['max_properties_bytes', 'http.routes.schemas.path', 'global.pennant']);
        $config['http']['guard'] = self::PROJECT_GUARD;
        $this->publish($config);

        $this->assertSame(2000, ConfigDefaults::read('max_properties_bytes'));
        $this->assertSame('tracked_events/schemas', ConfigDefaults::read('http.routes.schemas.path'));
        $this->assertSame('event-analytics-tracking', ConfigDefaults::read('global.pennant.tracking_flag'));
        $this->assertSame(self::PROJECT_GUARD, ConfigDefaults::read('http.guard'));
    }

    public function test_a_key_present_as_null_is_not_replaced_by_its_default(): void
    {
        $config = self::stub();
        $config['max_properties_bytes'] = null;
        $this->publish($config);

        // Null is the project's own value (invalid here, which validation reports), not a missing key.
        $this->assertNull(ConfigDefaults::read('max_properties_bytes'));
    }

    public function test_a_missing_events_key_means_no_events(): void
    {
        $config = self::stub();
        unset($config['events']);
        $this->publish($config);

        $this->assertSame([], ConfigDefaults::read('events'));
    }

    public function test_the_published_events_are_read_as_they_are_never_merged_with_the_stubs(): void
    {
        $config = self::stub();
        $config['events'] = [self::STUB_EVENT => $config['events'][self::STUB_EVENT]];
        $this->publish($config);

        $this->assertSame([self::STUB_EVENT], array_keys(ConfigDefaults::read('events')));
    }

    public function test_the_event_the_tests_use_is_one_of_the_stubs_default_events(): void
    {
        // Many tests change or delete STUB_EVENT's entry in the stub. If the defaults lose it, this
        // fails first, with a clear reason, instead of those tests failing for an unclear one or
        // passing without testing anything.
        $this->assertArrayHasKey(self::STUB_EVENT, self::stub()['events']);
    }
}
