<?php

namespace Hdruk\EventAnalytics\Console\Commands;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Console\Concerns\ChecksConfig;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Export\SchemaExporter;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Prints the exported events, the schema route's payload encoded as the route encodes it, or
 * writes them to a file. Unlike the route, it ignores the global tracking switch, so the schemas
 * can be exported (for example at build time) while tracking is off. Events disabled in the
 * config or by an override are left out, as they are from the route.
 */
final class ExportCommand extends Command
{
    use ChecksConfig;

    protected $signature = 'event-analytics:export
        {path? : Write the payload to this file instead of printing it}
        {--pretty : Indent the JSON}';

    protected $description = 'Export the interaction events\' schemas, as the schema route serves them';

    public function handle(ConfigValidator $validator): int
    {
        if (! $this->configIsUsable($validator)) {
            return self::FAILURE;
        }

        try {
            $payload = app(SchemaExporter::class)->payload();
        } catch (TrackingFailedException $e) {
            return $this->driverFailed('settings driver', $e->causeClass);
        }

        $json = json_encode($payload, SchemaExporter::JSON_FLAGS | JSON_THROW_ON_ERROR | ($this->option('pretty') ? JSON_PRETTY_PRINT : 0))."\n";

        $path = $this->argument('path');
        if (! is_string($path)) {
            // Raw, so the console never reads a pattern's `<` as a formatting tag.
            $this->output->write($json, options: OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if (! self::write($path, $json)) {
            $this->error("Could not write $path.");

            return self::FAILURE;
        }

        $this->info('Exported '.count((array) $payload['events'])." events to $path.");

        return self::SUCCESS;
    }

    /**
     * Whether the file was written. A missing directory or a permission error is a PHP warning,
     * which Laravel's error handler turns into an exception, so both outcomes are checked.
     */
    private static function write(string $path, string $json): bool
    {
        try {
            return file_put_contents($path, $json) !== false;
        } catch (Throwable) {
            return false;
        }
    }
}
