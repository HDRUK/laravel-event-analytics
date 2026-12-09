<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\RawSql;

use Illuminate\Support\Facades\DB;

// Never loaded: the raw-SQL scanner test reads this file as text to prove the scanner finds raw SQL.
final class UsesRawSql
{
    public function examples(): void
    {
        DB::raw('1');
        DB::table('t')->whereRaw('1 = 1');
        DB::table('t')->orWhereRaw('1 = 1');
    }
}
