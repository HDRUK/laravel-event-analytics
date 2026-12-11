<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Console;

use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;

/**
 * For tests of the package's artisan commands. The commands are registered whether or not the
 * config is published, so a test publishes (or leaves unpublished) what it needs and runs them.
 */
abstract class CommandTestCase extends TestCase
{
    /** A stub event of the interaction channel, enabled by default. */
    protected const INTERACTION_EVENT = 'pages.viewed';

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
