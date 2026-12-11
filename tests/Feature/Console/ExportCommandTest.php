<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Console;

use Hdruk\EventAnalytics\Export\SchemaExporter;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `event-analytics:export {path?} {--pretty}`: the schema route's payload, printed or written to
 * a file.
 */
final class ExportCommandTest extends CommandTestCase
{
    private const COMMAND = 'event-analytics:export';

    /** The stub's interaction events that are enabled, in config order. */
    private const STUB_EVENTS = ['pages.viewed', 'clicks.clicked_referral_link'];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/event-analytics-export-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);

        parent::tearDown();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_an_invalid_config_exits_1_and_writes_nothing(): void
    {
        $this->publishWith(['global.tracking_enabled' => 'yes']);
        $path = $this->directory.'/schemas.json';

        [$exitCode, $output] = $this->runCommand(self::COMMAND, ['path' => $path]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Invalid event-analytics config: global.tracking_enabled must be true or false; run php artisan event-analytics:list --validate.', $output);
        $this->assertFileDoesNotExist($path);
    }

    public function test_an_unpublished_config_exits_1(): void
    {
        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The event-analytics config is not published', $output);
    }

    public function test_an_unwritable_path_exits_1_naming_the_path(): void
    {
        $this->publishWith();
        $path = $this->directory.'/missing-directory/schemas.json';

        [$exitCode, $output] = $this->runCommand(self::COMMAND, ['path' => $path]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString("Could not write $path.", $output);
    }

    public function test_a_settings_driver_error_exits_1_naming_only_the_error_class(): void
    {
        $this->publishWith(['settings.driver' => DatabaseEventSettingsRepository::class]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The settings driver failed with '.QueryException::class.'.', $output);
        $this->assertStringNotContainsString('tracked_event_settings', $output);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function everyCommand(): iterable
    {
        yield 'export' => [self::COMMAND, []];
        yield 'export --pretty' => [self::COMMAND, ['--pretty' => true]];
        yield 'list' => ['event-analytics:list', []];
        yield 'list --validate' => ['event-analytics:list', ['--validate' => true]];
        yield 'toggle' => ['event-analytics:toggle', ['event' => self::INTERACTION_EVENT, '--disable' => true]];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    #[DataProvider('everyCommand')]
    public function test_no_command_prints_the_token_connection_details_or_env_values(string $command, array $parameters): void
    {
        // Sentinels where the config holds secrets, connection details and env values, and in an
        // unknown key, which list --validate names.
        $secrets = [
            'http.routes.schemas.token' => self::SENTINEL,
            'queue.connection' => self::SENTINEL,
            'queue.name' => self::SENTINEL,
            'settings.cache_store' => self::SENTINEL,
            'unknown_key' => self::SENTINEL,
        ];

        $this->publishWith($secrets);
        [, $output] = $this->runCommand($command, $parameters);
        $this->assertStringNotContainsString(self::SENTINEL, $output);

        // Invalid values, so the command prints problems instead: a problem names the key, never
        // the value.
        $this->publishWith([...$secrets, 'strict' => self::SENTINEL, 'global.driver' => self::SENTINEL]);
        [, $output] = $this->runCommand($command, $parameters);
        $this->assertStringNotContainsString(self::SENTINEL, $output);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_it_prints_the_payload_encoded_as_the_schema_route_encodes_it(): void
    {
        $this->publishWith();

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(0, $exitCode);
        $this->assertSame(json_encode(app(SchemaExporter::class)->payload(), SchemaExporter::JSON_FLAGS)."\n", $output);
        $this->assertSame(self::STUB_EVENTS, array_keys(json_decode($output, true)['events']));
    }

    public function test_pretty_prints_the_same_payload_indented(): void
    {
        $this->publishWith();

        [$exitCode, $output] = $this->runCommand(self::COMMAND, ['--pretty' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertSame(json_encode(app(SchemaExporter::class)->payload(), SchemaExporter::JSON_FLAGS | JSON_PRETTY_PRINT)."\n", $output);
    }

    public function test_a_path_gets_the_payload_and_the_output_names_it(): void
    {
        $this->publishWith();
        $path = $this->directory.'/schemas.json';

        [$exitCode, $output] = $this->runCommand(self::COMMAND, ['path' => $path]);

        $this->assertSame(0, $exitCode);
        $this->assertSame(json_encode(app(SchemaExporter::class)->payload(), SchemaExporter::JSON_FLAGS)."\n", file_get_contents($path));
        $this->assertStringContainsString("Exported 2 events to $path.", $output);
    }

    public function test_no_exported_events_writes_an_empty_events_object(): void
    {
        $this->publishWith([], [self::STUB_EVENTS[0] => ['enabled' => false], self::STUB_EVENTS[1] => ['enabled' => false]]);
        $path = $this->directory.'/schemas.json';

        [$exitCode, $output] = $this->runCommand(self::COMMAND, ['path' => $path]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString("Exported 0 events to $path.", $output);
        $this->assertStringContainsString('"events":{}', (string) file_get_contents($path));
    }

    public function test_it_ignores_the_global_tracking_switch(): void
    {
        $this->publishWith(['global.tracking_enabled' => false]);

        [$exitCode, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(0, $exitCode);
        $this->assertSame(self::STUB_EVENTS, array_keys(json_decode($output, true)['events']));
    }

    public function test_an_event_disabled_by_an_override_is_left_out(): void
    {
        $this->publishWith();
        $this->useDatabaseSettings();
        $this->runCommand('event-analytics:toggle', ['event' => self::INTERACTION_EVENT, '--disable' => true]);

        [, $output] = $this->runCommand(self::COMMAND);

        $this->assertSame(['clicks.clicked_referral_link'], array_keys(json_decode($output, true)['events']));
    }
}
