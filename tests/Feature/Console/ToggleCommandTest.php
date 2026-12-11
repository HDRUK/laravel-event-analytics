<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Console;

use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `event-analytics:toggle {event} {--enable} {--disable} {--causer=on|off} {--reset}`: sets or
 * clears an event's overrides in a writable settings repository.
 */
final class ToggleCommandTest extends CommandTestCase
{
    private const COMMAND = 'event-analytics:toggle';

    private const EVENT = ['event' => self::INTERACTION_EVENT];

    /** An event that is off in the stub. */
    private const DISABLED_EVENT = 'clicks.clicked_internal_link';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function everyChange(): iterable
    {
        yield 'enable' => [['--enable' => true]];
        yield 'disable' => [['--disable' => true]];
        yield 'causer' => [['--causer' => 'off']];
        yield 'reset' => [['--reset' => true]];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('everyChange')]
    public function test_a_read_only_settings_repository_exits_1_explaining_why(array $options): void
    {
        $this->publishWith();

        [$exitCode, $output] = $this->runCommand(self::COMMAND, [...self::EVENT, ...$options]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The settings driver is read-only, so events can\'t be toggled: set settings.driver to DatabaseEventSettingsRepository or the product\'s own writable repository, or change the event in the config.', $output);
    }

    public function test_an_invalid_config_exits_1_and_changes_nothing(): void
    {
        $this->publishWith(['global.tracking_enabled' => 'yes']);
        $this->useDatabaseSettings();

        [$exitCode, $output] = $this->runCommand(self::COMMAND, [...self::EVENT, '--disable' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Invalid event-analytics config: global.tracking_enabled must be true or false; run php artisan event-analytics:list --validate.', $output);
        // Read from the table: the repository can't be resolved while the config is invalid.
        $this->assertSame(0, DB::table('tracked_event_settings')->count());
    }

    public function test_an_unregistered_event_exits_1(): void
    {
        $this->publishWith();
        $this->useDatabaseSettings();

        [$exitCode, $output] = $this->runCommand(self::COMMAND, ['event' => 'pages.unknown', '--enable' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('"pages.unknown" is not a registered event; run php artisan event-analytics:list to see them.', $output);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidOptions(): iterable
    {
        $choose = 'Choose one of --enable, --disable or --reset, and/or --causer=on|off.';

        yield 'no option' => [[], $choose];
        yield 'enable and disable' => [['--enable' => true, '--disable' => true], '--enable and --disable can\'t be used together.'];
        yield 'reset and enable' => [['--reset' => true, '--enable' => true], '--reset can\'t be used with any other option.'];
        yield 'reset and causer' => [['--reset' => true, '--causer' => 'on'], '--reset can\'t be used with any other option.'];
        yield 'causer not on or off' => [['--causer' => 'yes'], '--causer must be on or off.'];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    #[DataProvider('invalidOptions')]
    public function test_missing_or_conflicting_options_exit_1_and_change_nothing(array $options, string $message): void
    {
        $this->publishWith();
        $this->useDatabaseSettings();

        [$exitCode, $output] = $this->runCommand(self::COMMAND, [...self::EVENT, ...$options]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString($message, $output);
        $this->assertOverrides(null, null, app(EventSettingsRepository::class)->get(self::INTERACTION_EVENT));
    }

    public function test_a_settings_driver_error_exits_1_naming_only_the_error_class(): void
    {
        // The database driver without its table.
        $this->publishWith(['settings.driver' => DatabaseEventSettingsRepository::class]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND, [...self::EVENT, '--disable' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The settings driver failed with '.QueryException::class.'.', $output);
        $this->assertStringNotContainsString('tracked_event_settings', $output);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_disable_overrides_the_config_and_prints_before_and_after(): void
    {
        $this->publishWith();
        $this->useDatabaseSettings();

        [$exitCode, $output] = $this->runCommand(self::COMMAND, [...self::EVENT, '--disable' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Before: enabled yes (registry), track_causer yes (registry)', $output);
        $this->assertStringContainsString('After: enabled no (override), track_causer yes (registry)', $output);
        $this->assertOverrides(false, null, app(EventSettingsRepository::class)->get(self::INTERACTION_EVENT));
    }

    public function test_enable_overrides_an_event_the_config_disables(): void
    {
        $this->publishWith();
        $this->useDatabaseSettings();

        $this->runCommand(self::COMMAND, ['event' => self::DISABLED_EVENT, '--enable' => true]);

        $this->assertTrue(app(EventSettingsRepository::class)->get(self::DISABLED_EVENT)->enabled);
    }

    public function test_causer_alone_keeps_the_enabled_override(): void
    {
        $this->publishWith();
        $this->useDatabaseSettings();
        app(EventSettingsRepository::class)->set(self::INTERACTION_EVENT, false, null);

        [$exitCode, $output] = $this->runCommand(self::COMMAND, [...self::EVENT, '--causer' => 'off']);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('After: enabled no (override), track_causer no (override)', $output);
        $this->assertOverrides(false, false, app(EventSettingsRepository::class)->get(self::INTERACTION_EVENT));
    }

    public function test_enable_with_causer_sets_both(): void
    {
        $this->publishWith();
        $this->useDatabaseSettings();

        $this->runCommand(self::COMMAND, [...self::EVENT, '--enable' => true, '--causer' => 'on']);

        $this->assertOverrides(true, true, app(EventSettingsRepository::class)->get(self::INTERACTION_EVENT));
    }

    public function test_reset_clears_both_overrides(): void
    {
        $this->publishWith();
        $this->useDatabaseSettings();
        app(EventSettingsRepository::class)->set(self::INTERACTION_EVENT, false, false);

        [$exitCode, $output] = $this->runCommand(self::COMMAND, [...self::EVENT, '--reset' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Before: enabled no (override), track_causer no (override)', $output);
        $this->assertStringContainsString('After: enabled yes (registry), track_causer yes (registry)', $output);
        $this->assertOverrides(null, null, app(EventSettingsRepository::class)->get(self::INTERACTION_EVENT));
    }

    public function test_the_change_is_read_at_once_through_the_settings_cache(): void
    {
        $this->publishWith(['settings.cache_ttl' => 3600]);
        $this->useDatabaseSettings();
        $repository = app(EventSettingsRepository::class);
        // Read once, so the value is cached before the command changes it.
        $repository->get(self::INTERACTION_EVENT);

        $this->runCommand(self::COMMAND, [...self::EVENT, '--disable' => true]);

        $this->assertFalse($repository->get(self::INTERACTION_EVENT)->enabled);
    }
}
