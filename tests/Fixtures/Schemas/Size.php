<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

/** An enum without backing values: Rule::enum() accepts it, but it has no values to export. */
enum Size
{
    case Small;
    case Large;
}
