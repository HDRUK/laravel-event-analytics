<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Console;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Gates\ConfigTrackingGate;
use Hdruk\EventAnalytics\Schemas\EmptySchema;
use Hdruk\EventAnalytics\Schemas\PageViewedSchema;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * `event-analytics:list {--validate}`: the table of events, and the full config check that only
 * the command reports (missing and unknown keys, and a config_version mismatch).
 */
final class ListCommandTest extends CommandTestCase
{
    private const COMMAND = 'event-analytics:list';

    private const VALIDATE = ['--validate' => true];

    private const SPATIE_OFF = "Spatie's activity log is switched off (activitylog.enabled), so no event is written.";

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_an_invalid_config_exits_1_pointing_to_validate(): void
    {
        $this->publishWith(['global.tracking_enabled' => 'yes', 'write_mode' => 'sync']);

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Invalid event-analytics config: global.tracking_enabled must be true or false, and 1 more problem; run php artisan event-analytics:list --validate.', $output);
    }

    public function test_an_unpublished_config_exits_1_naming_vendor_publish(): void
    {
        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The event-analytics config is not published: run php artisan vendor:publish --tag=event-analytics-config.', $output);
    }

    public function test_a_settings_driver_error_exits_1_naming_only_the_error_class(): void
    {
        // The database driver, without its table: the query fails with the SQL in its message.
        $this->publishWith();
        config(['event-analytics.settings.driver' => DatabaseEventSettingsRepository::class]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The settings driver failed with '.QueryException::class.'.', $output);
        $this->assertStringNotContainsString('tracked_event_settings', $output);
    }

    public function test_validate_exits_1_listing_each_problem_by_key(): void
    {
        $this->publishWith(['global.tracking_enabled' => 'yes'], [self::INTERACTION_EVENT => ['channel' => self::STRING_CHANNEL]]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND, self::VALIDATE);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Problems (tracking is stopped until they are fixed):', $output);
        $this->assertStringContainsString('- global.tracking_enabled must be true or false.', $output);
        $this->assertStringContainsString('- event "pages.viewed": channel must be a Channel case.', $output);
    }

    public function test_validate_and_the_runtime_use_the_same_validator(): void
    {
        // A problem only this validator reports: the command lists it, and tracking throws with it,
        // so every rule test of the validator covers both.
        $this->publishWith();
        $this->app->instance(ConfigValidator::class, new class extends ConfigValidator
        {
            public function problems(?array $config): array
            {
                return ['custom.key must be a sentinel.'];
            }
        });

        [$exitCode, $output] = $this->runCommand(self::COMMAND, self::VALIDATE);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('- custom.key must be a sentinel.', $output);
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('custom.key must be a sentinel');
        app(EventTracker::class)->track(self::INTERACTION_EVENT);
    }

    public function test_validate_exits_1_for_a_missing_published_config(): void
    {
        [$exitCode, $output] = $this->runCommand(self::COMMAND, self::VALIDATE);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('- The event-analytics config is not published: run php artisan vendor:publish --tag=event-analytics-config.', $output);
    }

    public function test_validate_exits_1_for_a_lower_config_version(): void
    {
        $this->publishWith();
        $this->app->instance(ConfigValidator::class, new ConfigValidator(currentVersion: 2));

        [$exitCode, $output] = $this->runCommand(self::COMMAND, self::VALIDATE);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('- config_version is lower than the package\'s config version (2)', $output);
    }

    public function test_validate_exits_1_for_a_higher_config_version(): void
    {
        $this->publishWith(['config_version' => 2]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND, self::VALIDATE);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('- config_version is higher than the package\'s config version (1)', $output);
    }

    public function test_validate_exits_1_for_an_unknown_key_naming_its_event(): void
    {
        $this->publishWith(['colour' => 'blue'], [self::INTERACTION_EVENT => ['colour' => 'blue']]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND, self::VALIDATE);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('- Unknown key colour: it is ignored.', $output);
        $this->assertStringContainsString('- event "pages.viewed": unknown key colour: it is ignored.', $output);
    }

    public function test_validate_exits_1_for_a_missing_key(): void
    {
        $config = self::stub();
        unset($config['write_mode']);
        $this->publish($config);

        [$exitCode, $output] = $this->runCommand(self::COMMAND, self::VALIDATE);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Notices (tracking continues):', $output);
        $this->assertStringContainsString('- write_mode is missing: the package default is used.', $output);
        $this->assertStringNotContainsString('Problems', $output);
    }

    public function test_the_commands_print_problems_and_never_write_the_log_line(): void
    {
        $this->publishWith(['global.tracking_enabled' => 'yes']);

        $this->runCommand(self::COMMAND);
        $this->runCommand(self::COMMAND, self::VALIDATE);
        $this->runCommand('event-analytics:export');
        $this->runCommand('event-analytics:toggle', ['event' => self::INTERACTION_EVENT, '--enable' => true]);

        $this->assertSame([], $this->logged);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_validate_on_the_default_registry_exits_0(): void
    {
        $this->publishWith();

        [$exitCode, $output] = $this->runCommand(self::COMMAND, self::VALIDATE);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('The event-analytics config is valid.', $output);
    }

    public function test_it_lists_every_event_with_its_effective_values_and_their_source(): void
    {
        $this->publishWith([], ['users.created' => ['write_mode' => WriteMode::Queue, 'routes' => ['users.store', 'admin.users.*'], 'track_causer' => false]]);
        $this->useDatabaseSettings();
        app(EventSettingsRepository::class)->set(self::INTERACTION_EVENT, false, null);

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['Event', 'Channel', 'Schema', 'Enabled', 'Track causer', 'Write mode', 'Routes'], $this->tableRow($output, 'Event'));
        $this->assertSame(
            ['pages.viewed', 'interaction', PageViewedSchema::class, 'no (override)', 'yes (registry)', 'sync (global)', '-'],
            $this->tableRow($output, self::INTERACTION_EVENT),
        );
        $this->assertSame(
            ['users.created', 'server', EmptySchema::class, 'yes (registry)', 'no (registry)', 'queue (event)', 'users.store, admin.users.*'],
            $this->tableRow($output, 'users.created'),
        );
        $this->assertSame(
            ['clicks.clicked_internal_link', 'no (registry)'],
            array_values(array_intersect_key($this->tableRow($output, 'clicks.clicked_internal_link'), [0 => true, 3 => true])),
        );
        $this->assertCount(count(self::stub()['events']), array_filter(explode("\n", $output), fn (string $line): bool => preg_match('/^\| [a-z0-9_]+\.[a-z0-9_]+ /', $line) === 1));
    }

    /**
     * @return array<string, array{bool, bool, string}>
     */
    public static function globalSwitches(): array
    {
        return [
            'both on' => [true, true, 'tracking on, attribution on'],
            'tracking off' => [false, true, 'tracking off, attribution on'],
            'attribution off' => [true, false, 'tracking on, attribution off'],
        ];
    }

    #[DataProvider('globalSwitches')]
    public function test_the_global_switches_are_shown_above_the_table(bool $tracking, bool $attribution, string $expected): void
    {
        $this->publishWith(['global.tracking_enabled' => $tracking, 'global.attribution_enabled' => $attribution]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Global switches ('.ConfigTrackingGate::class."): $expected.", $output);
        $this->assertStringNotContainsString(self::SPATIE_OFF, $output);
        $this->assertLessThan(strpos($output, '| Event'), strpos($output, 'Global switches'));
    }

    public function test_spatie_logging_switched_off_is_shown_above_the_table(): void
    {
        $this->publishWith();
        config(['activitylog.enabled' => false]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString(self::SPATIE_OFF, $output);
    }

    public function test_a_gate_error_exits_1_naming_only_the_error_class(): void
    {
        $this->publishWith();
        $this->app->instance(TrackingGate::class, new class(self::SENTINEL) implements TrackingGate
        {
            public function __construct(private string $message) {}

            public function trackingEnabled(): bool
            {
                throw new RuntimeException($this->message);
            }

            public function attributionEnabled(): bool
            {
                return true;
            }
        });

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(1, $exitCode);
        $this->assertSame('The tracking gate failed with '.RuntimeException::class.'.', trim($output));
    }

    public function test_a_missing_global_write_mode_shows_the_package_default(): void
    {
        $config = self::stub();
        unset($config['write_mode']);
        $this->publish($config);

        [, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame('sync (default)', $this->tableRow($output, self::INTERACTION_EVENT)[5]);
    }

    /**
     * The cells of the table row for an event.
     *
     * @return list<string>
     */
    private function tableRow(string $output, string $event): array
    {
        foreach (explode("\n", $output) as $line) {
            $cells = array_map(trim(...), explode('|', trim($line, " |\r")));
            if ($cells[0] === $event) {
                return $cells;
            }
        }

        $this->fail("No table row for $event.");
    }
}
