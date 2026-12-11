<?php

namespace Hdruk\EventAnalytics\Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds raw SQL calls in PHP files. NoRawSqlTest uses it to keep raw SQL out of src/.
 *
 * Why raw SQL is forbidden in the package:
 *
 * - Much of what the package stores is untrusted: front-end payloads sent to the HTTP endpoint,
 *   and request or response data read by the middleware. SQL injection is unreachable only
 *   because every value reaches the database as a bound parameter, through Spatie's activity()
 *   builder and Eloquent, and `properties` is stored JSON-encoded. Raw SQL is the one place where
 *   a value could be put into a query string by mistake.
 * - Bound parameters are safe by construction. Raw SQL is safe only if each fragment is checked,
 *   which a reviewer can miss and a later change can break.
 * - The package doesn't choose the database. Rows go to whichever connection and table the
 *   product configures for spatie/laravel-activitylog, so the query builder also keeps the package
 *   independent of the SQL dialect.
 *
 * The test scans the source for the call names rather than relying on code review alone, so a
 * raw SQL call fails the build even when a review misses it.
 */
final class RawSqlScanner
{
    /** Matches DB::raw and every *whereRaw variant (whereRaw, orWhereRaw), in any case. */
    private const PATTERN = '/DB::raw|whereRaw/i';

    /**
     * @return list<string> one "path:line" entry per offending line
     */
    public static function scan(string $directory): array
    {
        $findings = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            foreach (file($file->getPathname()) ?: [] as $index => $line) {
                if (preg_match(self::PATTERN, $line) === 1) {
                    $findings[] = $file->getPathname().':'.($index + 1);
                }
            }
        }

        sort($findings);

        return $findings;
    }
}
