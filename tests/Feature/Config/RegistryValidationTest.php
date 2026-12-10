<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Config;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CountingSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\InvalidCaseSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\ModelClassCalls;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\NotAContract;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\FixtureSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The checks on the event registry: event key format, `subject_types` entries, and every case of
 * the `subjects` enum.
 */
final class RegistryValidationTest extends TestCase
{
    private const EVENT = 'datasets.viewed';

    private const SENTINEL = 'SENTINEL-VALUE-7f3a';

    private const KEY_FORMAT = 'the key must be log_name.event, each part 1 to 64 lowercase letters, digits or _.';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string|int}>
     */
    public static function badKeys(): iterable
    {
        yield 'no dot' => ['datasets'];
        yield 'empty log name' => ['.viewed'];
        yield 'empty event' => ['datasets.'];
        yield 'two dots' => ['datasets.viewed.twice'];
        yield 'uppercase log name' => ['Datasets.viewed'];
        yield 'uppercase event' => ['datasets.Viewed'];
        yield 'hyphen' => ['data-sets.viewed'];
        yield 'space' => ['datasets viewed.x'];
        yield 'leading space' => [' datasets.viewed'];
        yield 'trailing newline' => ["datasets.viewed\n"];
        yield 'non-ASCII letter' => ['datasets.viewéd'];
        yield 'log name over 64 characters' => [str_repeat('a', 65).'.viewed'];
        yield 'event over 64 characters' => ['datasets.'.str_repeat('a', 65)];
        yield 'an integer key (events written as a list)' => [0];
    }

    #[DataProvider('badKeys')]
    public function test_a_bad_event_key_is_one_problem_naming_the_key(string|int $key): void
    {
        $config = self::withEvents([$key => ['schema' => FixtureSchema::class]]);

        $this->assertSame(["event \"$key\": ".self::KEY_FORMAT], $this->validator()->problems($config));
    }

    public function test_a_bad_key_is_listed_before_the_problems_in_its_entry(): void
    {
        $config = self::withEvents(['Datasets.viewed' => ['schema' => FixtureSchema::class, 'enabled' => 1]]);

        $this->assertSame([
            'event "Datasets.viewed": '.self::KEY_FORMAT,
            'event "Datasets.viewed": enabled must be true or false.',
        ], $this->validator()->problems($config));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function subjectTypesOutsideTheEnum(): iterable
    {
        yield 'a single case, not in an array' => [TrackingSubject::Dataset];
        yield 'a string, even the backing value' => [['dataset']];
        yield 'a case of another enum' => [[InvalidCaseSubject::Valid]];
        yield 'null' => [[null]];
        yield 'one bad entry among good ones' => [[TrackingSubject::Dataset, 'user']];
    }

    #[DataProvider('subjectTypesOutsideTheEnum')]
    public function test_subject_types_may_list_only_cases_of_the_subjects_enum(mixed $subjectTypes): void
    {
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => $subjectTypes]], TrackingSubject::class);

        $this->assertSame(
            ['event "'.self::EVENT.'": subject_types must be an array of TrackingSubject cases.'],
            $this->validator()->problems($config),
        );
    }

    /**
     * @return iterable<string, array{0: mixed, 1: list<string>}>
     */
    public static function subjectTypesWithInvalidSubjects(): iterable
    {
        yield 'cases: only subjects is a problem' => [[TrackingSubject::Dataset], []];
        yield 'not an array' => ['dataset', ['event "'.self::EVENT.'": subject_types must be an array.']];
    }

    /**
     * While subjects itself is invalid, that is the problem reported; subject_types is only
     * checked to be an array, so one mistake isn't reported again for every event.
     *
     * @param  list<string>  $subjectTypesProblems
     */
    #[DataProvider('subjectTypesWithInvalidSubjects')]
    public function test_subject_types_is_only_checked_to_be_an_array_while_subjects_is_invalid(mixed $subjectTypes, array $subjectTypesProblems): void
    {
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => $subjectTypes]]);
        $config['subjects'] = 7;

        $this->assertSame(
            ['subjects must be null or name a string-backed enum implementing '.TrackableSubject::class.'.', ...$subjectTypesProblems],
            $this->validator()->problems($config),
        );
    }

    public function test_any_subject_types_entry_is_a_problem_while_subjects_is_null(): void
    {
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => [TrackingSubject::Dataset]]]);

        $this->assertSame(
            ['event "'.self::EVENT.'": subject_types must be empty while subjects is null.'],
            $this->validator()->problems($config),
        );
    }

    public function test_a_missing_subjects_key_is_treated_as_null(): void
    {
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => [TrackingSubject::Dataset]]]);
        unset($config['subjects']);

        $this->assertSame(
            ['event "'.self::EVENT.'": subject_types must be empty while subjects is null.'],
            $this->validator()->problems($config),
        );
    }

    public function test_every_invalid_case_of_the_subjects_enum_is_a_problem_even_when_no_event_lists_it(): void
    {
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class]], InvalidCaseSubject::class);

        $this->assertSame([
            'subjects case InvalidCaseSubject::Throws must return an existing Eloquent model class from modelClass().',
            'subjects case InvalidCaseSubject::Missing must return an existing Eloquent model class from modelClass().',
            'subjects case InvalidCaseSubject::NotAModel must return an existing Eloquent model class from modelClass().',
        ], $this->validator()->problems($config));
    }

    public function test_an_event_listing_invalid_cases_is_a_problem_naming_the_event_the_field_and_the_cases(): void
    {
        // The cases are also problems of their own (fixing a case fixes every event listing it);
        // the event's problem shows which events are affected. A valid case is not named.
        $config = self::withEvents(
            [self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => [InvalidCaseSubject::Valid, InvalidCaseSubject::Throws, InvalidCaseSubject::Missing]]],
            InvalidCaseSubject::class,
        );

        $this->assertSame([
            'subjects case InvalidCaseSubject::Throws must return an existing Eloquent model class from modelClass().',
            'subjects case InvalidCaseSubject::Missing must return an existing Eloquent model class from modelClass().',
            'subjects case InvalidCaseSubject::NotAModel must return an existing Eloquent model class from modelClass().',
            'event "'.self::EVENT.'": subject_types lists InvalidCaseSubject::Throws, InvalidCaseSubject::Missing, whose modelClass() must return an existing Eloquent model class.',
        ], $this->validator()->problems($config));
    }

    public function test_an_event_listing_only_valid_cases_of_an_enum_with_invalid_ones_adds_no_problem(): void
    {
        $config = self::withEvents(
            [self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => [InvalidCaseSubject::Valid]]],
            InvalidCaseSubject::class,
        );

        $this->assertCount(3, $this->validator()->problems($config));
    }

    public function test_an_invalid_subjects_setting_is_one_problem_and_subject_types_are_not_checked_against_it(): void
    {
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => [TrackingSubject::Dataset]]], NotAContract::class);

        $problems = $this->validator()->problems($config);

        $this->assertCount(1, $problems);
        $this->assertStringStartsWith('subjects must be null or name a string-backed enum', $problems[0]);
    }

    public function test_each_subjects_case_model_class_is_called_once_per_validation_however_many_events_list_it(): void
    {
        // modelClass() is project code, which may be slow, so it runs once per case per validation.
        $config = self::withEvents([
            self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => [CountingSubject::First, CountingSubject::Second]],
            'datasets.listed' => ['schema' => FixtureSchema::class, 'subject_types' => [CountingSubject::First]],
        ], CountingSubject::class);
        ModelClassCalls::$count = 0;

        $problems = $this->validator()->problems($config);

        $this->assertSame([], $problems);
        $this->assertSame(count(CountingSubject::cases()), ModelClassCalls::$count);
    }

    public function test_subject_problems_never_include_the_value(): void
    {
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => [self::SENTINEL]]], TrackingSubject::class);

        $problems = $this->validator()->problems($config);

        $this->assertCount(1, $problems);
        $this->assertStringNotContainsString(self::SENTINEL, $problems[0]);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function environments(): iterable
    {
        yield 'testing (strict by default)' => ['testing'];
        yield 'production (not strict)' => ['production'];
    }

    #[DataProvider('environments')]
    public function test_a_registry_problem_throws_on_use_in_every_environment_with_tracking_switched_off(string $environment): void
    {
        $this->app['env'] = $environment;
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => ['dataset']]], TrackingSubject::class);
        $config['global']['tracking_enabled'] = false;
        $this->publish($config);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('event "'.self::EVENT.'": subject_types must be an array of TrackingSubject cases');

        $this->app->make(ConfigValidator::class)->ensureValid();
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function goodKeys(): iterable
    {
        yield 'shortest' => ['a.b'];
        yield 'snake case' => ['clicks.clicked_referral_link'];
        yield 'digits' => ['v2_items.item_9'];
        yield '64 characters each side' => [str_repeat('a', 64).'.'.str_repeat('b', 64)];
    }

    #[DataProvider('goodKeys')]
    public function test_a_good_event_key_is_accepted(string $key): void
    {
        $config = self::withEvents([$key => ['schema' => FixtureSchema::class]]);

        $this->assertSame([], $this->validator()->problems($config));
    }

    public function test_subject_types_listing_cases_of_the_subjects_enum_are_accepted(): void
    {
        $config = self::withEvents(
            [self::EVENT => ['schema' => FixtureSchema::class, 'subject_types' => [TrackingSubject::Dataset, TrackingSubject::User]]],
            TrackingSubject::class,
        );

        $this->assertSame([], $this->validator()->problems($config));
    }

    public function test_a_subjects_enum_that_no_event_lists_is_accepted_when_its_cases_are_valid(): void
    {
        $config = self::withEvents([self::EVENT => ['schema' => FixtureSchema::class]], TrackingSubject::class);

        $this->assertSame([], $this->validator()->problems($config));
    }

    /**
     * The stub with its events replaced, and optionally a subjects enum.
     *
     * @param  array<array-key, mixed>  $events
     * @return array<string, mixed>
     */
    private static function withEvents(array $events, ?string $subjects = null): array
    {
        $config = self::stub();
        $config['events'] = $events;
        $config['subjects'] = $subjects;

        return $config;
    }

    private function validator(): ConfigValidator
    {
        return new ConfigValidator;
    }
}
