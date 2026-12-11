<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Config;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Rules\SafeUrl;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\NotAContract;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ConfigurableSchema;
use Hdruk\EventAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Checking each event's schema class when the config is validated, once, before anything is
 * tracked:
 *
 * - building its rules() must not throw;
 * - building its rules() must not query the database;
 * - an interaction event's rules must stay within the exportable rule subset;
 * - a nested object's array rule must list exactly its keys, on every channel.
 *
 * Validating the properties of each tracked event is tested in PropertyValidationTest.
 */
final class SchemaConfigValidationTest extends TestCase
{
    private const EVENT = 'links.clicked';

    private const QUERY_PROBLEM_ONE = 'event "links.clicked": the schema\'s rules() queried the database (queries run: 1); rules() must build its rules without side effects or database queries.';

    private const URL_PROBLEM = 'event "links.clicked": property "link": rule "url" is outside the exportable rule subset: it accepts javascript: and data: URLs; use SafeUrl.';

    protected function tearDown(): void
    {
        ConfigurableSchema::reset();

        parent::tearDown();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_plain_url_on_an_interaction_schema_names_the_event_property_rule_and_reason(): void
    {
        ConfigurableSchema::$rules = ['link' => ['required', 'string', 'url']];

        $this->assertSame([self::URL_PROBLEM], $this->problems(Channel::Interaction));
    }

    public function test_a_property_problem_names_the_event_and_property(): void
    {
        ConfigurableSchema::$rules = ['code' => ['required']];

        $this->assertSame(
            ['event "links.clicked": property "code": it needs exactly one type rule (string, integer, boolean, list, uuid, Rule::enum or a rule class such as SafePath), and has none.'],
            $this->problems(Channel::Interaction),
        );
    }

    public function test_every_problem_in_the_schema_is_listed(): void
    {
        ConfigurableSchema::$rules = ['link' => ['string', 'url'], 'tags' => ['array'], 'ok' => [new SafeUrl]];

        // link: url; tags: array, and so no type rule.
        $this->assertCount(3, $this->problems(Channel::Interaction));
    }

    public function test_a_schema_whose_rules_throw_is_a_problem_naming_the_exception_but_not_its_message(): void
    {
        ConfigurableSchema::$throws = true;

        $this->assertSame(
            ['event "links.clicked": building the schema\'s rules threw RuntimeException; rules() must build its rules without side effects or database queries.'],
            $this->problems(Channel::Interaction),
        );
    }

    public function test_a_server_schema_whose_rules_throw_is_a_problem_too(): void
    {
        ConfigurableSchema::$throws = true;

        $this->assertSame(
            ['event "links.clicked": building the schema\'s rules threw RuntimeException; rules() must build its rules without side effects or database queries.'],
            $this->problems(Channel::Server),
        );
    }

    public function test_a_schema_whose_rules_throw_is_a_problem_whatever_the_channel_value(): void
    {
        ConfigurableSchema::$throws = true;
        $config = self::withEvent(Channel::Interaction);
        unset($config['events'][self::EVENT]['channel']);

        $this->assertCount(1, (new ConfigValidator)->problems($config));
    }

    /**
     * @return iterable<string, array{0: Channel}>
     */
    public static function channels(): iterable
    {
        yield 'server' => [Channel::Server];
        yield 'interaction' => [Channel::Interaction];
    }

    #[DataProvider('channels')]
    public function test_a_schema_whose_rules_query_the_database_is_a_problem(Channel $channel): void
    {
        ConfigurableSchema::$queries = 1;
        ConfigurableSchema::$rules = ['link' => ['required', new SafeUrl]];

        $this->assertSame([self::QUERY_PROBLEM_ONE], $this->problems($channel));
    }

    public function test_the_problem_counts_the_queries(): void
    {
        ConfigurableSchema::$queries = 3;

        $this->assertSame(
            ['event "links.clicked": the schema\'s rules() queried the database (queries run: 3); rules() must build its rules without side effects or database queries.'],
            $this->problems(Channel::Server),
        );
    }

    public function test_each_querying_event_reports_only_its_own_queries(): void
    {
        // The listener is registered once: registered on each build, it would count each query
        // once more for every event before.
        ConfigurableSchema::$queries = 1;
        $config = self::withEvent(Channel::Server);
        $config['events']['links.opened'] = $config['events']['links.clicked'];

        $this->assertSame(
            [self::QUERY_PROBLEM_ONE, str_replace('links.clicked', 'links.opened', self::QUERY_PROBLEM_ONE)],
            (new ConfigValidator)->problems($config),
        );
    }

    public function test_a_schema_that_queries_then_throws_is_one_problem(): void
    {
        ConfigurableSchema::$queries = 1;
        ConfigurableSchema::$throws = true;

        $this->assertCount(1, $this->problems(Channel::Server));
    }

    public function test_each_validation_counts_afresh(): void
    {
        $validator = new ConfigValidator;
        ConfigurableSchema::$queries = 1;
        $validator->problems(self::withEvent(Channel::Server));
        ConfigurableSchema::$queries = 0;

        $this->assertSame([], $validator->problems(self::withEvent(Channel::Server)));
    }

    public function test_an_invalid_schema_is_used_throws_naming_the_problem(): void
    {
        ConfigurableSchema::$rules = ['link' => ['required', 'string', 'url']];
        $this->publish(self::withEvent(Channel::Interaction));

        $this->expectException(InvalidConfigException::class);
        // The summary line ends each problem without its full stop.
        $this->expectExceptionMessage(rtrim(self::URL_PROBLEM, '.'));

        $this->app->make(ConfigValidator::class)->ensureValid();
    }

    public function test_an_invalid_schema_class_is_only_the_existing_schema_problem(): void
    {
        $config = self::withEvent(Channel::Interaction);
        $config['events'][self::EVENT]['schema'] = NotAContract::class;

        $this->assertCount(1, (new ConfigValidator)->problems($config));
    }

    public function test_an_invalid_channel_skips_the_schema_check(): void
    {
        ConfigurableSchema::$rules = ['link' => ['url']];
        $config = self::withEvent(Channel::Interaction);
        $config['events'][self::EVENT]['channel'] = self::STRING_CHANNEL;

        $problems = (new ConfigValidator)->problems($config);

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('channel', $problems[0]);
    }

    public function test_schema_problems_follow_the_events_field_problems(): void
    {
        ConfigurableSchema::$rules = ['link' => ['url']];
        $config = self::withEvent(Channel::Interaction);
        $config['events'][self::EVENT]['enabled'] = 'yes';

        $problems = (new ConfigValidator)->problems($config);

        $this->assertStringContainsString('enabled', $problems[0]);
        $this->assertStringContainsString('property "link"', $problems[1]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_a_server_schema_may_use_rules_outside_the_exportable_subset(): void
    {
        ConfigurableSchema::$rules = ['link' => ['url'], 'user' => ['exists:users,id'], 'before' => ['array'], 'before.name' => ['string'], 'code' => ['regex:/^a$/i']];

        $this->assertSame([], $this->problems(Channel::Server));
    }

    public function test_an_event_without_a_channel_is_a_server_event(): void
    {
        ConfigurableSchema::$rules = ['link' => ['url']];
        $config = self::withEvent(Channel::Interaction);
        unset($config['events'][self::EVENT]['channel']);

        $this->assertSame([], (new ConfigValidator)->problems($config));
    }

    public function test_an_interaction_schema_within_the_subset_has_no_problems(): void
    {
        ConfigurableSchema::$rules = ['link' => ['required', new SafeUrl]];

        $this->assertSame([], $this->problems(Channel::Interaction));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * The stub with one event, using the configurable schema, in place of its events.
     *
     * @return array<string, mixed>
     */
    private static function withEvent(Channel $channel): array
    {
        $config = self::stub();
        $config['events'] = [self::EVENT => ['schema' => ConfigurableSchema::class, 'channel' => $channel]];

        return $config;
    }

    /**
     * @return list<string>
     */
    private function problems(Channel $channel): array
    {
        return (new ConfigValidator)->problems(self::withEvent($channel));
    }
}
