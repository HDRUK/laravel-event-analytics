<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Console;

use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;

/**
 * For tests of the package's artisan commands. The commands are registered whether or not the
 * config is published, so a test publishes (or leaves unpublished) what it needs and runs them.
 */
abstract class CommandTestCase extends TestCase
{
    protected const SETTINGS_MIGRATION = __DIR__.'/../../../database/migrations/create_tracked_event_settings_table.php.stub';

    /** A value that must never appear in command output. */
    protected const SENTINEL = 'SENTINEL-VALUE-7f3a';

    /** A stub event of the interaction channel, enabled by default. */
    protected const INTERACTION_EVENT = 'pages.viewed';

    /**
     * Publishes the stub with some keys changed, and event fields changed separately.
     *
     * @param  array<string, mixed>  $changes  dot-notation key => value
     * @param  array<string, array<string, mixed>>  $eventChanges  event key => field => value
     */
    protected function publishWith(array $changes = [], array $eventChanges = []): void
    {
        $config = self::stub();
        foreach ($changes as $key => $value) {
            Arr::set($config, $key, $value);
        }
        foreach ($eventChanges as $event => $fields) {
            $config['events'][$event] = [...$config['events'][$event] ?? [], ...$fields];
        }

        $this->publish($config);
    }

    /**
     * Creates the settings table and makes DatabaseEventSettingsRepository the settings driver.
     */
    protected function useDatabaseSettings(): void
    {
        (require self::SETTINGS_MIGRATION)->up();

        config(['event-analytics.settings.driver' => DatabaseEventSettingsRepository::class]);
    }

    /**
     * Runs a command and returns its exit code and everything it printed.
     *
     * @param  array<string, mixed>  $parameters
     * @return array{0: int, 1: string}
     */
    protected function runCommand(string $command, array $parameters = []): array
    {
        $exitCode = Artisan::call($command, $parameters);

        return [$exitCode, Artisan::output()];
    }
}
