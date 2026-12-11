<?php

namespace Hdruk\EventAnalytics\Console\Commands;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Console\Concerns\ChecksConfig;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Hdruk\EventAnalytics\Settings\EventSettings;
use Illuminate\Console\Command;
use LogicException;
use Throwable;

/**
 * Sets or clears an event's overrides in the settings repository: --enable or --disable, and/or
 * --causer=on|off; or --reset, which clears both so the registry's values apply again. An option
 * that isn't given keeps the event's current override.
 *
 * Needs a writable repository, such as DatabaseEventSettingsRepository: the default
 * ConfigEventSettingsRepository is read-only (its set() and reset() throw LogicException). The
 * repository clears its cached read of the event, so the change applies on the next tracked call.
 */
final class ToggleCommand extends Command
{
    use ChecksConfig;

    private const READ_ONLY = 'The settings driver is read-only, so events can\'t be toggled: set settings.driver to DatabaseEventSettingsRepository or the product\'s own writable repository, or change the event in the config.';

    protected $signature = 'event-analytics:toggle
        {event : The event key, e.g. pages.viewed}
        {--enable : Enable the event}
        {--disable : Disable the event}
        {--causer= : Store the causer (on) or not (off)}
        {--reset : Clear the overrides, so the registry\'s values apply}';

    protected $description = 'Enable or disable an event, or its causer, in the settings repository';

    public function handle(ConfigValidator $validator, EventRegistry $registry): int
    {
        if (! $this->configIsUsable($validator)) {
            return self::FAILURE;
        }

        $key = $this->argument('event');
        if (! $registry->has($key)) {
            $this->error("\"$key\" is not a registered event; run php artisan event-analytics:list to see them.");

            return self::FAILURE;
        }

        $optionsProblem = $this->optionsProblem();
        if ($optionsProblem !== null) {
            $this->error($optionsProblem);

            return self::FAILURE;
        }

        $definition = $registry->get($key);

        try {
            $settings = app(EventSettingsRepository::class);
            $before = $settings->get($definition->key);

            // Only the write tells a read-only repository apart: its set() and reset() throw
            // LogicException. A read error is caught first, as a driver error.
            try {
                $this->change($settings, $definition->key, $before);
            } catch (LogicException) {
                $this->error(self::READ_ONLY);

                return self::FAILURE;
            }

            $after = $settings->get($definition->key);
        } catch (Throwable $e) {
            return $this->driverFailed('settings driver', $e::class);
        }

        $this->line('Before: '.self::describe($before, $definition));
        $this->info('After: '.self::describe($after, $definition));

        return self::SUCCESS;
    }

    /**
     * Why the options can't be used together, or null when they can.
     */
    private function optionsProblem(): ?string
    {
        $enable = $this->option('enable');
        $disable = $this->option('disable');
        $causer = $this->option('causer');

        return match (true) {
            $this->option('reset') && ($enable || $disable || $causer !== null) => '--reset can\'t be used with any other option.',
            $enable && $disable => '--enable and --disable can\'t be used together.',
            $causer !== null && ! in_array($causer, ['on', 'off'], true) => '--causer must be on or off.',
            ! $this->option('reset') && ! $enable && ! $disable && $causer === null => 'Choose one of --enable, --disable or --reset, and/or --causer=on|off.',
            default => null,
        };
    }

    /**
     * Applies the options. set() replaces both overrides, so an option that isn't given passes
     * the current one on.
     *
     * @param  non-empty-lowercase-string  $key
     */
    private function change(EventSettingsRepository $settings, string $key, EventSettings $before): void
    {
        if ($this->option('reset')) {
            $settings->reset($key);

            return;
        }

        $enabled = match (true) {
            $this->option('enable') => true,
            $this->option('disable') => false,
            default => $before->enabled,
        };
        $causer = $this->option('causer');

        $settings->set($key, $enabled, $causer === null ? $before->trackCauser : $causer === 'on');
    }

    private static function describe(EventSettings $settings, EventDefinition $definition): string
    {
        return 'enabled '.self::withSource($settings->enabled, $definition->enabled)
            .', track_causer '.self::withSource($settings->trackCauser, $definition->trackCauser);
    }
}
