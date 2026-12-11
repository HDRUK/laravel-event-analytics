<?php

namespace Hdruk\EventAnalytics\Console\Commands;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Console\Concerns\ChecksConfig;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Hdruk\EventAnalytics\Settings\EventSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Throwable;

/**
 * Lists the registered events, or with --validate checks the whole config.
 *
 * The table shows each event's effective `enabled` and `track_causer`, and where each comes from:
 * the settings repository's override, or the registry (the config). The global switches, which
 * can still turn tracking off, aren't part of it.
 *
 * --validate lists every problem (which stops tracking) and every notice (missing keys, unknown
 * keys and a config_version different from the package's, which don't), and exits 1 if there are
 * any. Run it in CI or on deploy.
 */
final class ListCommand extends Command
{
    use ChecksConfig;

    protected $signature = 'event-analytics:list
        {--validate : Check the whole config, including missing and unknown keys and config_version}';

    protected $description = 'List the registered events, or check the config with --validate';

    public function handle(ConfigValidator $validator, EventRegistry $registry): int
    {
        if ($this->option('validate')) {
            return $this->validate($validator);
        }

        if (! $this->configIsUsable($validator)) {
            return self::FAILURE;
        }

        try {
            $gate = app(TrackingGate::class);
            $switches = sprintf('Global switches (%s): tracking %s, attribution %s.', $gate::class, self::onOff($gate->trackingEnabled()), self::onOff($gate->attributionEnabled()));
        } catch (Throwable $e) {
            return $this->driverFailed('tracking gate', $e::class);
        }

        $definitions = $registry->all();

        try {
            $settings = app(EventSettingsRepository::class);
            $overrides = array_map(fn (EventDefinition $definition): EventSettings => $settings->get($definition->key), $definitions);
        } catch (Throwable $e) {
            return $this->driverFailed('settings driver', $e::class);
        }

        // The switches above every event's own settings: see "Before relying on the table" in
        // docs/SETUP/commands.md for what else decides whether a row is written.
        $this->line($switches);
        if (config('activitylog.enabled') === false) {
            $this->warn("Spatie's activity log is switched off (activitylog.enabled), so no event is written.");
        }

        $this->table(
            ['Event', 'Channel', 'Schema', 'Enabled', 'Track causer', 'Write mode', 'Routes'],
            array_map(fn (EventDefinition $definition): array => $this->row($definition, $overrides[$definition->key]), $definitions),
        );

        return self::SUCCESS;
    }

    private function validate(ConfigValidator $validator): int
    {
        $config = config('event-analytics');
        $config = is_array($config) ? $config : null;

        $problems = $validator->problems($config);
        $notices = $validator->notices($config);

        if ($problems === [] && $notices === []) {
            $this->info('The event-analytics config is valid.');

            return self::SUCCESS;
        }

        $this->printFindings('Problems (tracking is stopped until they are fixed):', $problems);
        $this->printFindings('Notices (tracking continues):', $notices);

        return self::FAILURE;
    }

    /**
     * @param  list<non-empty-string>  $findings
     */
    private function printFindings(string $heading, array $findings): void
    {
        if ($findings === []) {
            return;
        }

        $this->error($heading);
        foreach ($findings as $finding) {
            $this->line("- $finding");
        }
    }

    /**
     * @return list<string>
     */
    private function row(EventDefinition $definition, EventSettings $overrides): array
    {
        return [
            $definition->key,
            $definition->channel->value,
            $definition->schema,
            self::withSource($overrides->enabled, $definition->enabled),
            self::withSource($overrides->trackCauser, $definition->trackCauser),
            self::writeModeWithSource($definition),
            $definition->routes === [] ? '-' : implode(', ', $definition->routes),
        ];
    }

    private static function onOff(bool $on): string
    {
        return $on ? 'on' : 'off';
    }

    /**
     * The event's effective write mode, and where it comes from: the event's own, the global
     * write_mode, or the package default when the global key is missing.
     */
    private static function writeModeWithSource(EventDefinition $definition): string
    {
        $source = match (true) {
            $definition->writeMode !== null => 'event',
            Arr::has((array) config('event-analytics'), 'write_mode') => 'global',
            default => 'default',
        };

        return ($definition->writeMode ?? ConfigDefaults::read('write_mode'))->value." ($source)";
    }
}
