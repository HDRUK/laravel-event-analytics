<?php

namespace Hdruk\EventAnalytics\Console\Concerns;

use Hdruk\EventAnalytics\Config\ConfigValidator;

/**
 * For the package's artisan commands. Each command checks the config before anything else, with
 * the validator tracking uses, and prints why it can't be used instead of throwing. The check
 * reads the config as it is now and never writes the log line that tracking writes.
 *
 * Messages name keys and classes, never config values, which could be secrets.
 */
trait ChecksConfig
{
    /**
     * Whether the config can be used; if not, prints why.
     */
    private function configIsUsable(ConfigValidator $validator): bool
    {
        $failure = $validator->failureMessage(config('event-analytics'));
        if ($failure !== null) {
            $this->error($failure);
        }

        return $failure === null;
    }

    /**
     * Prints that a driver failed, naming only the error's class: its message can hold
     * connection details or SQL.
     *
     * @param  'settings driver'|'tracking gate'  $driver
     * @param  class-string  $errorClass
     */
    private function driverFailed(string $driver, string $errorClass): int
    {
        $this->error("The $driver failed with $errorClass.");

        return self::FAILURE;
    }

    /**
     * An effective setting, and where it comes from: the settings repository's override, or the
     * registry (the config).
     */
    private static function withSource(?bool $override, bool $registered): string
    {
        $value = ($override ?? $registered) ? 'yes' : 'no';

        return $override === null ? "$value (registry)" : "$value (override)";
    }
}
