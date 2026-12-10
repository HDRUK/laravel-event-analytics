<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

/** An int-backed enum, for Rule::enum() exports. */
enum Priority: int
{
    case Low = 1;
    case High = 2;
}
