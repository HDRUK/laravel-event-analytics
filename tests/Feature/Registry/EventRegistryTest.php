<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Registry;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\UnknownEventException;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CountingConfigValidator;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\SwitchableConfigValidator;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\FixtureSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class EventRegistryTest extends TestCase
{
    private const VIEWED = 'datasets.viewed';

    private const LISTED = 'datasets.listed';

    private const CLICKED = 'links.clicked';

    private const UNKNOWN = 'nothing.happened';

    private const INDEX_ROUTE = 'datasets.index';

    private const SHOW_ROUTE = 'datasets.show';

    private const UNTRACKED_ROUTE = 'home';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * The registry methods that read every event. forRouteName reads the events only for a tracked
     * route, so it is tested with one (and an unpublished config has none).
     *
     * @return iterable<string, array{0: string}>
     */
    public static function uses(): iterable
    {
        foreach (['all', 'has', 'get', 'forChannel'] as $use) {
            yield $use => [$use];
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function usesInEachEnvironment(): iterable
    {
        foreach ([...self::uses(), 'forRouteName on a tracked route' => ['forRouteName on a tracked route']] as $name => [$use]) {
            yield "$name, testing" => [$use, 'testing'];
            yield "$name, production" => [$use, 'production'];
        }
    }

    #[DataProvider('usesInEachEnvironment')]
    public function test_an_invalid_config_throws_on_every_use_in_every_environment_with_tracking_switched_off(string $use, string $environment): void
    {
        $this->app['env'] = $environment;
        $config = self::withEvents(self::events());
        $config['events'][self::VIEWED]['channel'] = self::STRING_CHANNEL;
        $config['global']['tracking_enabled'] = false;
        $this->publish($config);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('event "'.self::VIEWED.'": channel must be a Channel case');

        $this->use($use);
    }

    #[DataProvider('uses')]
    public function test_an_unpublished_config_throws_on_every_use(string $use): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('vendor:publish');

        $this->use($use);
    }

    public function test_an_untracked_route_never_triggers_validation_even_with_an_invalid_config(): void
    {
        $validator = new CountingConfigValidator;
        $this->app->instance(ConfigValidator::class, $validator);
        $config = self::withEvents(self::events());
        $config['events'][self::VIEWED]['channel'] = self::STRING_CHANNEL;
        $this->publish($config);

        $this->assertSame([], $this->registry()->forRouteName(self::UNTRACKED_ROUTE));
        $this->assertSame(0, $validator->fullValidations);
    }

    public function test_malformed_route_patterns_in_an_invalid_config_are_skipped_without_validating(): void
    {
        // Route lookups read the config without validating it, so they must survive any shape.
        $validator = new CountingConfigValidator;
        $this->app->instance(ConfigValidator::class, $validator);
        $config = self::withEvents(self::events());
        $config['events'][self::VIEWED]['routes'] = [['datasets.index'], '', 5];
        $config['events'][self::LISTED]['routes'] = self::INDEX_ROUTE;
        $config['events']['broken.entry'] = FixtureSchema::class;
        $this->publish($config);

        $this->assertSame([], $this->registry()->forRouteName(self::UNTRACKED_ROUTE));
        $this->assertSame(0, $validator->fullValidations);
    }

    public function test_a_malformed_route_pattern_does_not_hide_the_events_later_patterns(): void
    {
        // The route is still tracked, so the invalid config is found and throws, rather than
        // the route silently going untracked.
        $config = self::withEvents(self::events());
        $config['events'][self::VIEWED]['routes'] = [['datasets.index'], self::UNTRACKED_ROUTE];
        $this->publish($config);

        $this->expectException(InvalidConfigException::class);

        $this->registry()->forRouteName(self::UNTRACKED_ROUTE);
    }

    public function test_the_route_index_is_built_once_per_process(): void
    {
        $this->publish(self::withEvents(self::events()));
        $registry = $this->registry();
        $registry->forRouteName(self::INDEX_ROUTE);

        $config = self::withEvents(self::events());
        $config['events'][self::LISTED]['routes'][] = self::UNTRACKED_ROUTE;
        $this->publish($config);

        $this->assertSame([], $registry->forRouteName(self::UNTRACKED_ROUTE));
    }

    public function test_a_tracked_route_triggers_validation(): void
    {
        $validator = new CountingConfigValidator;
        $this->app->instance(ConfigValidator::class, $validator);
        $this->publish(self::withEvents(self::events()));

        $this->registry()->forRouteName(self::INDEX_ROUTE);

        $this->assertSame(1, $validator->fullValidations);
    }

    public function test_the_validator_alone_decides_validity_so_a_change_to_its_result_reaches_every_registry_call(): void
    {
        $validator = new SwitchableConfigValidator;
        $this->app->instance(ConfigValidator::class, $validator);
        $this->publish(self::withEvents(self::events()));
        $registry = $this->registry();
        $registry->all();

        // The definitions are built and cached, but validity is the validator's alone: changing
        // its result is enough, with no registry cache to clear as well.
        $validator->failing = true;

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(SwitchableConfigValidator::MESSAGE);

        $registry->get(self::VIEWED);
    }

    public function test_the_definitions_are_built_once_and_reused(): void
    {
        $this->publish(self::withEvents(self::events()));
        $registry = $this->registry();

        // The same objects every time: built on first use, not on every call.
        $this->assertSame($registry->get(self::VIEWED), $registry->get(self::VIEWED));
        $this->assertSame($registry->all(), $registry->all());
        $this->assertSame($registry->get(self::VIEWED), $registry->forRouteName(self::SHOW_ROUTE)[0]);
    }

    public function test_using_every_registry_method_validates_the_config_only_once(): void
    {
        $validator = new CountingConfigValidator;
        $this->app->instance(ConfigValidator::class, $validator);
        $this->publish(self::withEvents(self::events()));
        $registry = $this->registry();

        // Every public method, each twice; tracked routes first (as the middleware would be), two
        // different ones, and an untracked one, which never validates.
        foreach ([1, 2] as $round) {
            $registry->forRouteName(self::INDEX_ROUTE);
            $registry->forRouteName(self::SHOW_ROUTE);
            $registry->forRouteName(self::UNTRACKED_ROUTE);
            $registry->all();
            $registry->has(self::VIEWED);
            $registry->get(self::VIEWED);
            $registry->forChannel(Channel::Interaction);
        }

        $this->assertSame(1, $validator->fullValidations);
    }

    public function test_getting_an_unknown_event_throws_naming_the_key(): void
    {
        $this->publish(self::withEvents(self::events()));

        $this->expectException(UnknownEventException::class);
        $this->expectExceptionMessage('Unknown event "'.self::UNKNOWN.'": it is not in the published config.');

        $this->registry()->get(self::UNKNOWN);
    }

    public function test_an_event_deleted_from_the_published_config_is_not_registered(): void
    {
        $config = self::stub();
        // Without this, a stub that lost STUB_EVENT would make the test pass without testing anything.
        $this->assertArrayHasKey(self::STUB_EVENT, $config['events']);
        unset($config['events'][self::STUB_EVENT]);
        $this->publish($config);
        $registry = $this->registry();

        // Every other default event is still registered, in config order; only the deleted one is gone.
        $this->assertSame(array_keys($config['events']), array_keys($registry->all()));
        $this->assertFalse($registry->has(self::STUB_EVENT));

        $this->expectException(UnknownEventException::class);
        $registry->get(self::STUB_EVENT);
    }

    public function test_a_route_pattern_matches_whole_route_names_only(): void
    {
        $this->publish(self::withEvents(self::events()));
        $registry = $this->registry();

        // LISTED's exact pattern matches neither name; VIEWED's `datasets.*` matches the longer
        // one, as `*` matches dots too.
        $this->assertSame([self::VIEWED], self::keys($registry->forRouteName(self::INDEX_ROUTE.'.extra')));
        $this->assertSame([], $registry->forRouteName('api.'.self::INDEX_ROUTE));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_events_load_from_the_published_config_only_in_config_order(): void
    {
        $this->publish(self::withEvents(self::events()));

        // None of the stub's default events: the published events are the full set.
        $this->assertSame([self::VIEWED, self::LISTED, self::CLICKED], array_keys($this->registry()->all()));
    }

    public function test_an_entry_with_only_a_schema_takes_every_default(): void
    {
        $this->publish(self::withEvents([self::VIEWED => ['schema' => FixtureSchema::class]]));

        $definition = $this->registry()->get(self::VIEWED);

        $this->assertEquals(new EventDefinition(self::VIEWED, FixtureSchema::class), $definition);
        $this->assertSame(Channel::Server, $definition->channel);
        $this->assertNull($definition->description);
        $this->assertSame([], $definition->subjectTypes);
        $this->assertFalse($definition->requiresAuth);
        $this->assertNull($definition->ability);
        $this->assertTrue($definition->enabled);
        $this->assertTrue($definition->trackCauser);
        $this->assertNull($definition->writeMode);
        $this->assertSame([], $definition->routes);
        $this->assertNull($definition->maxPropertiesBytes);
    }

    public function test_every_field_of_an_entry_is_read_and_the_key_is_split_into_log_name_and_event(): void
    {
        $this->publish(self::withEvents([self::VIEWED => [
            'schema' => FixtureSchema::class,
            'channel' => Channel::Interaction,
            'description' => 'dataset_opened',
            'subject_types' => [TrackingSubject::Dataset],
            'requires_auth' => true,
            'ability' => 'view',
            'enabled' => false,
            'track_causer' => false,
            'write_mode' => WriteMode::Queue,
            'routes' => [self::SHOW_ROUTE],
            'max_properties_bytes' => 500,
        ]], TrackingSubject::class));

        $definition = $this->registry()->get(self::VIEWED);

        $this->assertSame(self::VIEWED, $definition->key);
        $this->assertSame('datasets', $definition->logName);
        $this->assertSame('viewed', $definition->event);
        $this->assertSame(FixtureSchema::class, $definition->schema);
        $this->assertSame(Channel::Interaction, $definition->channel);
        $this->assertSame('dataset_opened', $definition->description);
        $this->assertSame([TrackingSubject::Dataset], $definition->subjectTypes);
        $this->assertTrue($definition->requiresAuth);
        $this->assertSame('view', $definition->ability);
        $this->assertFalse($definition->enabled);
        $this->assertFalse($definition->trackCauser);
        $this->assertSame(WriteMode::Queue, $definition->writeMode);
        $this->assertSame([self::SHOW_ROUTE], $definition->routes);
        $this->assertSame(500, $definition->maxPropertiesBytes);
    }

    public function test_has_reports_whether_an_event_is_registered(): void
    {
        $this->publish(self::withEvents(self::events()));

        $this->assertTrue($this->registry()->has(self::VIEWED));
        $this->assertFalse($this->registry()->has(self::UNKNOWN));
    }

    public function test_for_channel_returns_only_that_channels_events_keyed_by_event_key(): void
    {
        $this->publish(self::withEvents(self::events()));
        $registry = $this->registry();

        $this->assertSame([self::VIEWED, self::CLICKED], array_keys($registry->forChannel(Channel::Interaction)));
        $this->assertSame([self::LISTED], array_keys($registry->forChannel(Channel::Server)));
    }

    public function test_for_route_name_matches_exact_names_and_wildcards_in_registry_order(): void
    {
        $this->publish(self::withEvents(self::events()));
        $registry = $this->registry();

        // VIEWED lists 'datasets.*' and the exact show route; it is returned once.
        $this->assertSame([self::VIEWED], self::keys($registry->forRouteName(self::SHOW_ROUTE)));
        // Two events match the index route: VIEWED by its wildcard, LISTED by the exact name.
        $this->assertSame([self::VIEWED, self::LISTED], self::keys($registry->forRouteName(self::INDEX_ROUTE)));
        $this->assertSame([], $registry->forRouteName(self::UNTRACKED_ROUTE));
    }

    public function test_every_pattern_of_an_event_is_indexed_whatever_its_order(): void
    {
        // An exact name listed after a wildcard that doesn't cover it.
        $config = self::withEvents(self::events());
        $config['events'][self::VIEWED]['routes'] = ['datasets.*', self::UNTRACKED_ROUTE];
        $this->publish($config);

        $this->assertSame([self::VIEWED], self::keys($this->registry()->forRouteName(self::UNTRACKED_ROUTE)));
    }

    public function test_the_registry_is_one_instance_per_process(): void
    {
        $this->assertSame($this->registry(), $this->registry());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Three fixture events: two interaction events and one server event, with route patterns.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function events(): array
    {
        return [
            self::VIEWED => ['schema' => FixtureSchema::class, 'channel' => Channel::Interaction, 'routes' => ['datasets.*', self::SHOW_ROUTE]],
            self::LISTED => ['schema' => FixtureSchema::class, 'channel' => Channel::Server, 'routes' => [self::INDEX_ROUTE]],
            self::CLICKED => ['schema' => FixtureSchema::class, 'channel' => Channel::Interaction],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    private static function withEvents(array $events, ?string $subjects = null): array
    {
        $config = self::stub();
        $config['events'] = $events;
        $config['subjects'] = $subjects;

        return $config;
    }

    /**
     * @param  list<EventDefinition>  $definitions
     * @return list<string>
     */
    private static function keys(array $definitions): array
    {
        return array_map(fn (EventDefinition $definition): string => $definition->key, $definitions);
    }

    private function registry(): EventRegistry
    {
        return $this->app->make(EventRegistry::class);
    }

    private function use(string $use): void
    {
        $registry = $this->registry();

        match ($use) {
            'all' => $registry->all(),
            'has' => $registry->has(self::VIEWED),
            'get' => $registry->get(self::VIEWED),
            'forChannel' => $registry->forChannel(Channel::Server),
            'forRouteName on a tracked route' => $registry->forRouteName(self::INDEX_ROUTE),
        };
    }
}
