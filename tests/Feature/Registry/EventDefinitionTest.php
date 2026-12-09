<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Registry;

use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\FixtureSchema;
use Hdruk\EventAnalytics\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The key checks EventDefinition makes itself. A validated config never fails them; they protect
 * code that builds a definition directly, so an invalid definition can't exist.
 */
final class EventDefinitionTest extends TestCase
{
    private const LOG_NAME = 'datasets';

    private const EVENT = 'viewed';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * Keys not in `log_name.event` format. The last group breaks the constructor's docblock type
     * too: Larastan rejects them in package code, but a caller without it, or passing an untyped
     * value, can still reach the constructor with them at runtime.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function badKeys(): iterable
    {
        yield 'no dot' => ['datasets'];
        yield 'empty log name' => ['.viewed'];
        yield 'empty event' => ['datasets.'];
        yield 'two dots' => ['datasets.viewed.twice'];
        yield 'hyphen' => ['data-sets.viewed'];
        yield 'space' => ['datasets.viewed again'];
        yield 'leading space' => [' datasets.viewed'];
        yield 'trailing newline' => ["datasets.viewed\n"];
        yield 'leading newline' => ["\ndatasets.viewed"];
        yield 'non-ASCII letter' => ['datasets.viewéd'];
        yield 'log name over 64 characters' => [str_repeat('a', 65).'.viewed'];
        yield 'event over 64 characters' => ['datasets.'.str_repeat('a', 65)];
        // Outside the docblock type as well:
        yield 'empty' => [''];
        yield 'uppercase log name' => ['Datasets.viewed'];
        yield 'uppercase event' => ['datasets.Viewed'];
    }

    #[DataProvider('badKeys')]
    public function test_a_key_not_in_log_name_event_format_throws(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Event key \"$key\" must be log_name.event, each part 1 to 64 lowercase letters, digits or _.");

        new EventDefinition($key, FixtureSchema::class);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function configKeysThatAreNotLowercase(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase' => ['Datasets.viewed'];
    }

    #[DataProvider('configKeysThatAreNotLowercase')]
    public function test_from_config_throws_for_a_key_that_is_empty_or_not_lowercase(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Event key \"$key\" must be log_name.event, each part 1 to 64 lowercase letters, digits or _.");

        EventDefinition::fromConfig($key, ['schema' => FixtureSchema::class]);
    }

    public function test_from_config_also_checks_the_full_format_through_the_constructor(): void
    {
        // Lowercase and non-empty, so it passes fromConfig()'s own check; the format check is the
        // constructor's.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Event key "datasets.viewed.twice" must be log_name.event, each part 1 to 64 lowercase letters, digits or _.');

        EventDefinition::fromConfig('datasets.viewed.twice', ['schema' => FixtureSchema::class]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_key_is_split_into_log_name_and_event(): void
    {
        $definition = new EventDefinition(self::LOG_NAME.'.'.self::EVENT, FixtureSchema::class);

        $this->assertSame(self::LOG_NAME, $definition->logName);
        $this->assertSame(self::EVENT, $definition->event);
    }

    public function test_digits_and_underscores_are_accepted_in_both_parts(): void
    {
        $definition = new EventDefinition('v2_items.item_9', FixtureSchema::class);

        $this->assertSame('v2_items', $definition->logName);
        $this->assertSame('item_9', $definition->event);
    }

    public function test_parts_of_64_characters_are_accepted(): void
    {
        $logName = str_repeat('a', 64);
        $event = str_repeat('b', 64);

        $definition = new EventDefinition("$logName.$event", FixtureSchema::class);

        $this->assertSame($logName, $definition->logName);
        $this->assertSame($event, $definition->event);
    }
}
