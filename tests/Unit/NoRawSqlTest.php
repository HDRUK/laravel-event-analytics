<?php

namespace Hdruk\EventAnalytics\Tests\Unit;

use Hdruk\EventAnalytics\Tests\Support\RawSqlScanner;
use PHPUnit\Framework\TestCase;

final class NoRawSqlTest extends TestCase
{
    public function test_the_scanner_finds_each_raw_sql_call(): void
    {
        $fixture = realpath(__DIR__.'/../Fixtures/RawSql/UsesRawSql.php');

        $this->assertSame(
            [$fixture.':12', $fixture.':13', $fixture.':14'],
            RawSqlScanner::scan(dirname($fixture)),
        );
    }

    public function test_src_contains_no_raw_sql(): void
    {
        $this->assertSame([], RawSqlScanner::scan(__DIR__.'/../../src'));
    }
}
